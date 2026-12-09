<?php

namespace App\Controller;

use App\DataIter\DataIterPhoto;
use App\DataIter\DataIterPhotobook;
use App\DataIter\DataIterRootPhotobook;
use App\DataModel\DataModelPhotobook;
use App\DataModel\DataModelPhotobookFace;
use App\DataModel\DataModelPhotobookReactie;
use App\Exception\UnauthorizedException;
use App\Form\PhotoBookType;
use App\Legacy\Authentication\Authentication;
use App\Legacy\Database\DatabasePDO;
use App\Legacy\Policy\Policy;
use App\Storage\PhotoStorage;
use App\Utils\PhotoBookUtils;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\SubmitType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use ZipStream;


#[Route('/photos', requirements: ['book_id' => '\d+|liked|member(_\d+)+'])]
class PhotoBooksController extends AbstractController
{
    private AsciiSlugger $slugger;

    public function __construct(
        private DatabasePDO $db,
        private DataModelPhotobook $model,
        private Policy $policy,
        private PhotoBookUtils $photoBookUtils,
    ) {
        // No autowiring for custom options
        $this->slugger = new AsciiSlugger('en', ['en' => ['/' => '_', '\\' => '_']]);
    }

    #[Route('/', name: 'photos', methods: ['GET'])]
    #[Route('/{book_id}', name: 'photo_books.single', methods: ['GET'])]
    public function single(
        Authentication $auth,
        DataModelPhotobookReactie $commentModel,
        ?string $book_id = null,
    ): Response
    {
        $book = $this->photoBookUtils->getBook($book_id);

        if (!$this->policy->userCanRead($book))
            throw new UnauthorizedException();

        $context = [
            'book' => $book,
        ];

        if ($book instanceof DataIterRootPhotobook) {
            $comments = $commentModel->get_latest(10);
            $recentComments = [];

            foreach ($comments as $comment) {
                if (!isset($recentComments[$comment['foto']]))
                    $recentComments[$comment['foto']] = [$comment];
                else
                    $recentComments[$comment['foto']][] = $comment;
            }

            $context['recent_comments'] = $recentComments;
        }

        $response = $this->render('photos/books/single.html.twig', $context);

        // Don't check the userCanMarkAsRead policy. That's only used to determine whether the "Mark as read" button should be shown.
        if ($auth->loggedIn)
            $this->model->mark_read($auth->identity->get('id'), $book);

        return $response;
    }

    #[Route('/{book_id}/create', name: 'photo_books.create', methods: ['GET', 'POST'])]
    public function create(Request $request, string $book_id): Response|RedirectResponse
    {
        $book = $this->photoBookUtils->getBook($book_id)->new_book();

        if (!$this->policy->userCanCreate($book))
            throw new UnauthorizedException('You are not allowed to create new photo books inside this photo book.');

        $form = $this->createForm(PhotoBookType::class, $book, ['mapped' => false]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $new_book_id = $this->model->insert_book($book);
            return $this->redirectToRoute('photo_books.single', ['book_id' => $new_book_id]);
        }

        return $this->render('photos/books/form.html.twig', [
            'book' => $book,
            'form' => $form,
        ]);
    }

    #[Route('/{book_id}/update', name: 'photo_books.update', methods: ['GET', 'POST'])]
    public function update(Request $request, string $book_id): Response|RedirectResponse
    {
        $book = $this->photoBookUtils->getBook($book_id);

        if (!$this->policy->userCanUpdate($book))
            throw new UnauthorizedException('You are not allowed to edit this photobook.');

        $form = $this->createForm(PhotoBookType::class, $book, ['mapped' => false]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->model->update_book($book);
            return $this->redirectToRoute('photo_books.single', ['book_id' => $book->get_id()]);
        }

        return $this->render('photos/books/form.html.twig', [
            'book' => $book,
            'form' => $form,
        ]);
    }

    #[Route('/{book_id}/delete', name: 'photo_books.delete', methods: ['GET', 'POST'])]
    public function delete(Request $request, string $book_id): Response|RedirectResponse
    {
        $book = $this->photoBookUtils->getBook($book_id);

        if (!$this->policy->userCanDelete($book))
            throw new UnauthorizedException('You are not allowed to delete this photobook.');

        $form = $this->createFormBuilder()
            ->add('titel', TextType::class, [
                'label' => __('To confirm, enter the name of the photo book you are about to entirely delete'),
                'constraints' => [
                    new Assert\Callback(function ($value, ExecutionContextInterface $context, $payload) use ($book) {
                        if ($book->get('titel') != $value)
                            $context->buildViolation(__('Name doesn’t match book name.'))
                                ->atPath('password')
                                ->addViolation();
                    }),
                ],
            ])
            ->add('submit', SubmitType::class, ['label' => __('Delete photo book')])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->model->delete_book($book);
            return $this->redirectToRoute('photo_books.single', ['book_id' => $book['parent_id']]);
        }

        return $this->render('photos/books/confirm_delete_book.html.twig', [
            'book' => $book,
            'form' => $form,
        ]);
    }

    /** File types the uploader accepts: MIME type => file extension */
    const UPLOAD_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
    ];

    /** Maximum size of a single uploaded photo, in bytes */
    const UPLOAD_MAX_SIZE = 50 * 1024 * 1024;

    #[Route('/{book_id}/add_photos', name: 'photo_books.add_photos', methods: ['GET'])]
    public function addPhotos(string $book_id): Response
    {
        $book = $this->getUpdatableBook($book_id);

        // Only used to render the standard file input, uploading happens in JavaScript
        $form = $this->createFormBuilder(null, ['csrf_protection' => false])
            ->add('photos', FileType::class, [
                'label' => __('Photos'),
                'multiple' => true,
                'required' => false,
                'cta' => __('Choose photos…'),
                'attr' => ['accept' => implode(',', array_keys(self::UPLOAD_TYPES))],
            ])
            ->getForm();

        return $this->render('photos/books/add_photos.html.twig', [
            'book' => $book,
            'form' => $form,
            'accepted_types' => array_keys(self::UPLOAD_TYPES),
            'max_size' => self::UPLOAD_MAX_SIZE,
        ]);
    }

    /**
     * Step 1 of uploading: hand out presigned URLs, so the browser can upload
     * the photos straight to the object storage.
     */
    #[Route('/{book_id}/add_photos/sign', name: 'photo_books.add_photos.sign', methods: ['POST'])]
    public function addPhotosSign(Request $request, PhotoStorage $storage, string $book_id): JsonResponse
    {
        $book = $this->getUpdatableBook($book_id);
        $this->checkUploadCsrfToken($request, $book);

        $files = $request->toArray()['files'] ?? null;

        if (!is_array($files) || count($files) === 0 || count($files) > 1000)
            throw new BadRequestHttpException('Expected a list of files');

        $uploads = [];

        foreach ($files as $file) {
            $name = (string) ($file['name'] ?? '');
            $type = (string) ($file['type'] ?? '');
            $size = (int) ($file['size'] ?? 0);

            if (!isset(self::UPLOAD_TYPES[$type])) {
                $uploads[] = ['error' => sprintf(__('%s is not a JPEG, PNG or GIF image.'), $name)];
                continue;
            }

            if ($size <= 0 || $size > self::UPLOAD_MAX_SIZE) {
                $uploads[] = ['error' => sprintf(__('%s is larger than %d MB.'), $name, self::UPLOAD_MAX_SIZE / 1024 / 1024)];
                continue;
            }

            $key = $this->makeUploadKey($book, $name, self::UPLOAD_TYPES[$type]);

            $uploads[] = [
                'key' => $key,
                'url' => $storage->presignUpload($key, $type),
                'content_type' => $type,
            ];
        }

        return $this->json(['uploads' => $uploads]);
    }

    /**
     * Step 2 of uploading: called for each photo once the browser uploaded it
     * to the object storage. Adds the photo to the book.
     */
    #[Route('/{book_id}/add_photos/complete', name: 'photo_books.add_photos.complete', methods: ['POST'])]
    public function addPhotosComplete(Request $request, PhotoStorage $storage, string $book_id): JsonResponse
    {
        $book = $this->getUpdatableBook($book_id);
        $this->checkUploadCsrfToken($request, $book);

        $data = $request->toArray();
        $key = (string) ($data['key'] ?? '');
        $description = mb_substr(trim((string) ($data['description'] ?? '')), 0, 255);

        // Only accept keys we handed out for this book
        if (!str_starts_with($key, $this->getUploadPrefix($book)) || str_contains($key, '..'))
            throw new BadRequestHttpException('Invalid key');

        foreach ($book->get_photos() as $photo)
            if ($photo->get('filepath') === $key)
                return $this->json(['id' => $photo->get_id()]);

        try {
            $stat = $storage->stat($key);
        } catch (NotFoundHttpException $e) {
            return $this->json(['error' => __('The photo was not uploaded.')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            if ($stat['size'] > self::UPLOAD_MAX_SIZE)
                throw new \RuntimeException('Photo is too large');

            $iter = new DataIterPhoto($this->model, -1, [
                'boek' => $book->get_id(),
                'beschrijving' => $description,
                'filepath' => $key,
            ]);

            // The presigned URL doesn't enforce the file type, so check the actual
            // contents before anything (like ImageMagick) processes it.
            $info = @getimagesize($iter->get_local_path());
            if (!$info || !isset(self::UPLOAD_TYPES[$info['mime']]))
                throw new \RuntimeException("Uploaded file {$key} is not a JPEG, PNG or GIF image");

            $id = $this->model->insert($iter);
        } catch (\Exception $exception) {
            \Sentry\captureException($exception);
            $storage->delete($key);
            return $this->json(['error' => __('The photo could not be processed. Is it a valid image?')], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->json([
            'id' => $id,
            'url' => $this->generateUrl('photos.single', ['photo_id' => $id, 'book_id' => $book->get_id()]),
        ]);
    }

    /**
     * Step 3 of uploading: called when the browser is done uploading.
     */
    #[Route('/{book_id}/add_photos/finish', name: 'photo_books.add_photos.finish', methods: ['POST'])]
    public function addPhotosFinish(Request $request, DataModelPhotobookFace $faceModel, string $book_id): JsonResponse
    {
        $book = $this->getUpdatableBook($book_id);
        $this->checkUploadCsrfToken($request, $book);

        // Update photo book last_update timestamp
        $book['last_update'] = new \DateTime();
        $this->model->update_book($book);

        // Update faces (but re-run on all photos to align clusters)
        try {
            $faceModel->refresh_faces($book->get_photos());
        } catch (\Exception $exception) {
            // Face detection is optional, don't fail the upload because of it.
            \Sentry\captureException($exception);
        }

        return $this->json([
            'redirect' => $this->generateUrl('photo_books.single', ['book_id' => $book->get_id()]),
        ]);
    }

    private function getUpdatableBook(string $book_id): DataIterPhotobook
    {
        $book = $this->photoBookUtils->getBook($book_id);

        if (!($book instanceof DataIterPhotobook) || $book instanceof DataIterRootPhotobook || !ctype_digit((string) $book->get_id()))
            throw $this->createNotFoundException('Photos can only be added to regular photo books.');

        if (!$this->policy->userCanUpdate($book))
            throw new UnauthorizedException('You are not allowed to add photos to this photobook.');

        return $book;
    }

    private function checkUploadCsrfToken(Request $request, DataIterPhotobook $book): void
    {
        if (!$this->isCsrfTokenValid('add_photos_' . $book->get_id(), $request->headers->get('X-CSRF-Token')))
            throw new BadRequestHttpException('Invalid CSRF token');
    }

    private function getUploadPrefix(DataIterPhotobook $book): string
    {
        return sprintf('books/%d/', $book->get_id());
    }

    private function makeUploadKey(DataIterPhotobook $book, string $filename, string $extension): string
    {
        $basename = $this->slugger->slug(pathinfo($filename, PATHINFO_FILENAME))->lower()->truncate(80)->toString();

        return sprintf(
            '%s%s-%s.%s',
            $this->getUploadPrefix($book),
            bin2hex(random_bytes(6)), // Prevents collisions between photos with the same name
            $basename ?: 'photo',
            $extension,
        );
    }

    #[Route('/{book_id}/delete_photos', name: 'photo_books.delete_photos', methods: ['GET', 'POST'])]
    public function deletePhotos(
        Request $request,
        string $book_id,
        #[MapQueryParameter] array $photo_id,
    ): Response
    {
        $book = $this->photoBookUtils->getBook($book_id);

        if (!$this->policy->userCanUpdate($book))
            throw new UnauthorizedException('You are not allowed to delete photos from this photobook.');

        $photos = [];
        foreach ($photo_id as $id)
            if ($photo = $this->model->get_iter($id))
                $photos[] = $photo;

        $form = $this->createFormBuilder(null, ['action' => $request->getUri()])
            ->add('submit', SubmitType::class, ['label' => __('Delete photos')])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            foreach ($photos as $photo)
                $this->model->delete($photo);
            return $this->redirectToRoute('photo_books.single', ['book_id' => $book->get_id()]);
        }

        return $this->render('photos/books/confirm_delete_photos.html.twig', [
            'book' => $book,
            'photos' => $photos,
            'form' => $form,
        ]);
    }


    #[Route('/{book_id}/update_photo_order', name: 'photo_books.update_photo_order', methods: ['POST'])]
    public function updatePhotoOrder(Request $request, string $book_id): Response
    {
        $order = $request->getPayload()->all('order');

        if (!$order)
            throw new BadRequestHttpException('Order parameter missing');

        $book = $this->photoBookUtils->getBook($book_id);

        if (!$this->policy->userCanUpdate($book))
            throw new UnauthorizedException('You are not allowed to edit this photobook.');

        foreach ($book->get_photos() as $photo) {
            $index = \array_search($photo->get_id(), $order);

            if ($index === false)
                continue;

            $photo->set('sort_index', $index);
            $this->model->update($photo);
        }

        return $response = new Response();
    }

    #[Route('/{book_id}/update_book_order', name: 'photo_books.update_book_order', methods: ['POST'])]
    public function updateBookOrder(Request $request, string $book_id): Response
    {
        $order = $request->getPayload()->all('order');

        if (!$order)
            throw new BadRequestHttpException('Order parameter missing');

        $parent = $this->photoBookUtils->getBook($book_id);

        if (!$this->policy->userCanUpdate($parent))
            throw new UnauthorizedException('You are not allowed to edit this photobook.');

        foreach ($parent->get_books() as $book) {
            $index = \array_search($book->get_id(), $order);

            if ($index === false)
                continue;

            $book->set('sort_index', $index);
            $this->model->update_book($book);
        }

        return $response = new Response();
    }

    #[Route('/{book_id}/face_detection', name: 'photo_books.face_detection', methods: ['GET', 'POST'])]
    public function faceDetection(
        Request $request,
        DataModelPhotobookFace $faceModel,
        ?string $book_id = null,
    ): Response
    {
        $book = $this->photoBookUtils->getBook($book_id);

        if (!$this->policy->userCanRead($book))
            throw new UnauthorizedException();

        $form = $this->createFormBuilder(null, ['csrf_token_id' => 'cluster_photos_' . $book->get_id()])
            ->add('submit', SubmitType::class, ['label' => __('Re-run face detection')])
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (!$this->policy->userCanUpdate($book))
                throw new UnauthorizedException();

            $photos = $book->get_photos();
            $faceModel->refresh_faces($photos);
        }

        $faces = $faceModel->get_for_book($book);

        $clusters = ['null' => []];
        foreach ($faces as $face) {
            $clusterId = $face['cluster_id'] ? strval($face['cluster_id']) : 'null';
            if (!isset($clusters[$clusterId]))
                $clusters[$clusterId] = [];

            $memberId = $face['lid_id'];
            if (!isset($clusters[$clusterId][$memberId]))
                $clusters[$clusterId][$memberId] = [];

            $clusters[$clusterId][$memberId][] = $face;
        }

        return $this->render('photos/books/face_detection.html.twig', [
            'book' => $book,
            'clusters' => $clusters,
            'form' => $form,
        ]);
    }

    #[Route('/{book_id}/mark_read', name: 'photo_books.mark_read', methods: ['POST'])]
    public function markRead(Authentication $auth, Request $request, string $book_id): RedirectResponse
    {
        $book = $this->photoBookUtils->getBook($book_id);

        if (!$this->policy->userCanMarkAsRead($book))
            throw new UnauthorizedException();

        $form = $this->createFormBuilder(null, ['csrf_token_id' => 'mark_book_read_' . $book->get_id()])
            ->add('submit', SubmitType::class)
            ->getForm();
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $auth->loggedIn)
            $this->model->mark_read_recursively($auth->identity->get('id'), $book);

        return $this->redirectToRoute('photo_books.single', ['book_id' => $book->get_id()]);
    }

    private function streamZip(DataIterPhotobook $root): void
    {
        $books = [$root];

        // Make a list of all the books to be added to the zip
        // but filter out the books I can't read.
        for ($i = 0; $i < count($books); ++$i)
            foreach ($books[$i]['books_without_metadata'] as $child)
                if ($this->policy->userCanDownloadBook($child))
                    $books[] = $child;

        // Turn that list into a hashtable linking book id to book instance.
        $books = \array_combine(\array_column($books, 'id'), $books);

        $zip = new ZipStream\ZipStream(
            defaultEnableZeroHeader: true,
            sendHttpHeaders: false,
            defaultCompressionMethod: ZipStream\CompressionMethod::STORE,
        );

        // Now for each book find all photos and add them to the zip stream
        foreach ($books as $book)
        {
            // Create a path back to the root book to find a good file name
            $ancestors = [$book];

            while (
                end($ancestors)->get_id() != $root->get_id()
                && end($ancestors)->has_value('parent_id')
                && isset($books[end($ancestors)->get('parent_id')])
            )
                $ancestors[] = $books[end($ancestors)->get('parent_id')];

            $bookPath = \implode('/', \array_map(
                fn($b): string => (new \DateTime($b['date'] ?? 'now'))->format('Y-m-d') . '_' . $this->slugger->slug($b['titel']),
                \array_reverse($ancestors)
            ));

            foreach ($book->get_photos() as $photo)
            {
                // Skip photo's you cannot access
                if (!$this->policy->userCanRead($photo))
                    continue;

                // Let's just assume that the filename the photo already has is sane and safe
                $photoPath = $bookPath . '/' . \basename($photo->get('filepath'));

                // Calculate modification time
                if ($photo->has_value('created_on'))
                    $modificationTime = new \DateTime($photo->get('created_on'));
                else
                    $modificationTime = new \DateTime($photo->get('added_on') ?? 'now');

                // Skip originals we cannot find in the storage. Very bad indeed, but not
                // something that should block downloading of the others.
                try {
                    $stream = $photo->read_original_stream();
                } catch (NotFoundHttpException $e) {
                    continue;
                }

                // And finally add the photo to the actual stream
                $zip->addFileFromStream(
                    fileName: $photoPath,
                    stream: $stream,
                    lastModificationDateTime: $modificationTime,
                    comment: $photo->get('beschrijving') ?? '',
                );
                \fclose($stream);
            }
        }

        $zip->finish();
    }

    #[Route('/{book_id}/download', name: 'photo_books.download', methods: ['GET'])]
    public function download(Request $request, string $book_id): StreamedResponse
    {
        $book = $this->photoBookUtils->getBook($book_id);

        if (!$this->policy->userCanDownloadBook($book))
            throw new UnauthorizedException();

        // Disable PHP's time limit
        \set_time_limit(0);

        // Make sure we stop when the user is no longer listening
        \ignore_user_abort(false);

        $response = new StreamedResponse(function() use ($book): void {
            $this->streamZip($book);
        });
        $response->headers->set('Content-Description:', 'File Transfer');
        $response->headers->set('Content-Type', 'application/x-zip');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $this->slugger->slug($book->get('titel')) . '.zip"');
        $response->headers->set('Content-Transfer-Encodin', 'binary');
        $response->headers->set('X-Accel-Buffering', 'no');
        return $response;
    }


    #[Route('/{book_id}/download/confirm', name: 'photo_books.download.confirm', methods: ['GET'])]
    public function downloadConfirm(Request $request, PhotoStorage $storage, string $book_id): Response
    {
        $book = $this->photoBookUtils->getBook($book_id);

        if (!$this->policy->userCanDownloadBook($book))
            throw new UnauthorizedException();

        // Disable PHP's time limit
        \set_time_limit(0);

        // Make sure we stop when the user is no longer listening
        \ignore_user_abort(false);


        $books = [$book];

        // Make a list of all the books to be added to the zip
        // but filter out the books I can't read.
        for ($i = 0; $i < count($books); ++$i)
            foreach ($books[$i]['books_without_metadata'] as $child)
                if ($this->policy->userCanDownloadBook($child))
                    $books[] = $child;

        $keys = [];

        foreach ($books as $child)
            foreach ($child->get_photos() as $photo)
                if ($this->policy->userCanRead($photo))
                    $keys[] = $photo->get_storage_key();

        // Look up all sizes in parallel, photos missing from the storage are left out
        $sizes = $storage->sizes($keys);
        $totalPhotos = count(array_filter($keys, fn($key) => isset($sizes[$key])));
        $totalFileSize = array_sum(array_map(fn($key) => $sizes[$key] ?? 0, $keys));

        return $this->render('photos/books/confirm_download.html.twig', [
            'book' => $book,
            'total_photos' => $totalPhotos,
            'total_file_size' => $totalFileSize,
        ]);
    }

    #[Route('/competition', name: 'photo_books.competition', methods: ['GET'])]
    public function competition(Authentication $auth): Response
    {
        if (!$auth->loggedIn)
            throw new UnauthorizedException();

        $taggers = $this->db->query(<<<SQL
            SELECT
                l.id,
                l.voornaam,
                COUNT(f_f.id) tags,
                (SELECT
                    fav_l.voornaam
                FROM
                    foto_faces fav_faces
                LEFT JOIN leden fav_l ON
                    fav_l.id = fav_faces.lid_id
                WHERE
                    fav_faces.tagged_by = l.id
                GROUP BY
                    fav_l.id
                ORDER BY
                    COUNT(fav_l.id) DESC
                LIMIT 1) favorite
            FROM
                foto_faces f_f
            LEFT JOIN leden l ON
                l.id = f_f.tagged_by
            WHERE
                f_f.lid_id IS NOT NULL
            GROUP BY
                l.id
            ORDER BY
                tags DESC;
        SQL);

        $tagged = $this->db->query(<<<SQL
            SELECT
                l.id,
                l.voornaam,
                COUNT(f_f.id) tags
            FROM
                foto_faces f_f
            LEFT JOIN leden l ON
                l.id = f_f.lid_id
            WHERE
                f_f.lid_id IS NOT NULL
            GROUP BY
                l.id
            HAVING
                COUNT(f_f.id) > 50
            ORDER BY
                tags DESC
        SQL);

        return $this->render('photos/books/competition.html.twig', [
            'taggers' => $taggers,
            'tagged' => $tagged,
        ]);
    }

    #[Route('/slide', name: 'photo_books.slide', methods: ['GET'])]
    public function slide(): Response
    {
        $book = $this->model->get_random_book();
        $photos = $this->model->get_photos($book);

        shuffle($photos);

        return $this->render('photos/books/slide.html.twig', [
            'book' => $book,
            'photos' => $photos,
        ]);
    }

}
