<?php
namespace App\Form\Type;

use App\Storage\MediaStorage;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * An image upload field for a column that contains an image key (see MediaStorage).
 *
 * Shows the current image, a file input to upload a new one, and (if the field
 * isn't required) a checkbox to remove the image. Submitting without a file
 * keeps the current image.
 */
class MediaImageType extends AbstractType
{
    public function __construct(
        private MediaStorage $media,
        private ValidatorInterface $validator,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $fileConstraint = $this->getFileConstraint($options);

        $builder->add('file', FileType::class, [
            'label' => false,
            'required' => false, // An image may already be there, the NotBlank constraint on this field covers the rest
            'constraints' => [$fileConstraint],
            'error_bubbling' => true,
            'cta' => __('Choose an image…'),
            'attr' => [
                'accept' => implode(',', array_keys($this->getTypes($options))),
                'class' => 'has-name is-fullwidth',
            ],
        ]);

        if (!$options['required'])
            $builder->add('remove', CheckboxType::class, [
                'label' => __('Remove image'),
                'required' => false,
            ]);

        $builder->addModelTransformer(new CallbackTransformer(
            // Model (the key, or an old filemanager path) => children. 'current' isn't a child, so it's kept as it is.
            fn (?string $value): array => ['current' => $value, 'file' => null, 'remove' => false],

            // Children => model
            function (?array $data) use ($options, $fileConstraint): ?string {
                $current = $data['current'] ?? null;
                $file = $data['file'] ?? null;

                if ($file instanceof UploadedFile) {
                    // The constraint on the file field reports the error, but the form is
                    // validated after this runs, so make sure to never store invalid files.
                    if (count($this->validator->validate($file, $fileConstraint)) > 0)
                        return $current;

                    return $this->media->storeUpload($file, $options['folder'], $file->getClientOriginalName());
                }

                if (!empty($data['remove']))
                    return null;

                return $current;
            },
        ));
    }

    public function buildView(FormView $view, FormInterface $form, array $options): void
    {
        $current = $form->getData();

        $view->vars['current_url'] = $current ? $this->media->getUrl($current, $options['preview_width']) : null;
        $view->vars['current_name'] = $current ? basename($current) : null;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('folder');
        $resolver->setAllowedTypes('folder', 'string');

        $resolver->setDefaults([
            'compound' => true,
            'allow_svg' => false,
            'max_size' => '10M',
            'preview_width' => 400,
            'error_bubbling' => false,
            'by_reference' => false,
            'empty_data' => null,
            'constraints' => function (Options $options) {
                return $options['required']
                    ? [new Assert\NotBlank(['message' => __('Please upload an image.')])]
                    : [];
            },
        ]);

        $resolver->setAllowedTypes('allow_svg', 'bool');
    }

    public function getBlockPrefix(): string
    {
        return 'media_image';
    }

    private function getTypes(array $options): array
    {
        return MediaStorage::IMAGE_TYPES + ($options['allow_svg'] ? MediaStorage::SVG_TYPES : []);
    }

    private function getFileConstraint(array $options): Assert\File
    {
        $types = $this->getTypes($options);
        $extensions = strtoupper(implode(', ', array_unique(array_values($types))));

        return new Assert\File([
            'maxSize' => $options['max_size'],
            'mimeTypes' => array_keys($types),
            'mimeTypesMessage' => sprintf(__('Please upload an image (%s).'), $extensions),
        ]);
    }
}
