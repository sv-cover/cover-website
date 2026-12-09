<?php

namespace App\Controller;

use App\Storage\MediaStorage;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Serves uploaded images of pages, partners and events. These are public.
 */
class MediaController extends AbstractController
{
    /** Keys are never reused, so the browser can keep an image for a long time */
    const CACHE_MAX_AGE = 31536000;

    public function __construct(
        private MediaStorage $media,
    ) {
    }

    #[Route('/media/{path}', name: 'media', requirements: ['path' => '.+'], methods: ['GET'])]
    public function serve(
        Request $request,
        string $path,
        #[MapQueryParameter] ?int $w = null,
    ): Response
    {
        $key = MediaStorage::PREFIX . $path;

        if (str_contains($path, '..'))
            throw $this->createNotFoundException();

        // The contents of a key never change, so the ETag only depends on the key and width
        $width = $w ? $this->media->normalizeWidth($w) : null;
        $etag = hash('xxh128', $key . '|' . $width);

        $response = new Response();
        $response->setEtag($etag);
        $this->cacheHeaders($response);

        if ($response->isNotModified($request))
            return $response;

        // Throws NotFoundException (404) if the image doesn't exist
        [$contents, $type] = $this->media->render($key, $w);

        $response->setContent($contents);
        $response->headers->set('Content-Type', $type);
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        // SVG files can contain scripts. These don't run in an <img>, but block
        // them for people opening the file directly as well.
        if ($type === 'image/svg+xml')
            $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; sandbox");

        return $response;
    }

    private function cacheHeaders(Response $response): Response
    {
        $response->setPublic();
        $response->setMaxAge(self::CACHE_MAX_AGE);
        $response->setImmutable();
        return $response;
    }
}
