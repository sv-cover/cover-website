<?php

namespace App\Storage;

use App\Bridge\Filemanager;
use App\Exception\NotFoundException;
use App\Utils\ImageUtils;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

/**
 * Uploaded images of pages, partners and events (cover images, logos), stored
 * in the object storage under the media/ prefix.
 *
 * The database columns contain either a key in the object storage (starting
 * with media/) or, for images that have not been migrated yet, a path on the
 * old filemanager (filemanager.svcover.nl).
 */
class MediaStorage
{
    const PREFIX = 'media/';

    /** MIME type => file extension of images that can be uploaded */
    const IMAGE_TYPES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    const SVG_TYPES = [
        'image/svg+xml' => 'svg',
    ];

    /** Image formats that are resized, other formats are served as they are */
    const RESIZABLE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /** Requested widths are rounded up to a multiple of this, to limit the number of cached versions */
    const WIDTH_STEP = 100;
    const MAX_WIDTH = 2400;

    public function __construct(
        private PhotoStorage $storage,
        private Filemanager $filemanager,
        private UrlGeneratorInterface $urlGenerator,
        private TagAwareCacheInterface $mediaCache,
        private ImageUtils $imageUtils,
    ) {
    }

    public static function isMediaKey(?string $value): bool
    {
        return !empty($value) && str_starts_with($value, self::PREFIX);
    }

    /**
     * Store an uploaded image and return its key.
     *
     * @param string $folder e.g. "pages", "partners" or "events"
     */
    public function storeUpload(File $file, string $folder, ?string $originalName = null): string
    {
        $type = $file->getMimeType();
        $extension = (self::IMAGE_TYPES + self::SVG_TYPES)[$type] ?? null;

        if ($extension === null)
            throw new \InvalidArgumentException("Unsupported image type {$type}");

        $name = $originalName ?? $file->getFilename();
        $slug = (new AsciiSlugger())->slug(pathinfo($name, PATHINFO_FILENAME))->lower()->truncate(80)->toString();

        $key = sprintf(
            '%s%s/%s-%s.%s',
            self::PREFIX,
            trim($folder, '/'),
            bin2hex(random_bytes(6)), // Keys are never reused, so images can be cached forever
            $slug ?: 'image',
            $extension,
        );

        $stream = fopen($file->getPathname(), 'rb');
        try {
            $this->storage->write($key, $stream, $type);
        } finally {
            if (is_resource($stream))
                fclose($stream);
        }

        return $key;
    }

    /**
     * Get the public URL of an image, resized to $width if possible.
     */
    public function getUrl(?string $value, ?int $width = null): string
    {
        if (empty($value))
            return '';

        if (!self::isMediaKey($value))
            return $this->filemanager->getFileUrl($value, $width);

        $params = ['path' => substr($value, strlen(self::PREFIX))];

        if ($width && $this->isResizable($value))
            $params['w'] = $this->normalizeWidth($width);

        return $this->urlGenerator->generate('media', $params, UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * @return array{0: int, 1: int}|null width and height, or null if unknown
     */
    public function getImageSize(?string $value): ?array
    {
        if (empty($value))
            return null;

        if (!self::isMediaKey($value))
            return $this->filemanager->getImageSize($value);

        if (!$this->isResizable($value))
            return null;

        return $this->mediaCache->get($this->cacheKey($value, 'size'), function (ItemInterface $item) use ($value): ?array {
            try {
                $size = @getimagesizefromstring($this->storage->read($value));
            } catch (NotFoundException $e) {
                $item->expiresAfter(60); // Don't remember a missing image for long
                return null;
            }

            return $size ? [$size[0], $size[1]] : null;
        });
    }

    /**
     * Get the contents of an image, resized to (at most) $width.
     *
     * @return array{0: string, 1: string} contents and MIME type
     * @throws NotFoundException
     */
    public function render(string $key, ?int $width = null): array
    {
        if (!self::isMediaKey($key))
            throw new NotFoundException('Not a media key');

        $width = $width && $this->isResizable($key) ? $this->normalizeWidth($width) : null;

        return $this->mediaCache->get($this->cacheKey($key, $width ?? 'original'), function () use ($key, $width): array {
            $contents = $this->storage->read($key);

            if ($width)
                $contents = $this->resize($contents, $width);

            $type = (new \finfo(\FILEINFO_MIME_TYPE))->buffer($contents) ?: 'application/octet-stream';

            // finfo may not recognise SVG files without an XML declaration
            if (str_ends_with($key, '.svg'))
                $type = 'image/svg+xml';

            return [$contents, $type];
        });
    }

    public function normalizeWidth(int $width): int
    {
        $width = (int) ceil(max($width, 1) / self::WIDTH_STEP) * self::WIDTH_STEP;
        return min($width, self::MAX_WIDTH);
    }

    private function isResizable(string $value): bool
    {
        return in_array(strtolower(pathinfo($value, PATHINFO_EXTENSION)), self::RESIZABLE_EXTENSIONS);
    }

    private function resize(string $contents, int $width): string
    {
        $imagick = new \Imagick();
        $imagick->readImageBlob($contents);

        // Rotate according to the EXIF data, so it's still right after removing it
        $this->imageUtils->reorient($imagick);

        // Never upscale
        if ($imagick->getImageWidth() > $width)
            $imagick->scaleImage($width, 0);

        $this->imageUtils->stripExif($imagick);

        // Keep the format, so transparent PNG and WebP logos stay transparent
        if ($imagick->getImageFormat() === 'JPEG')
            $imagick->setInterlaceScheme(\Imagick::INTERLACE_PLANE);

        return $imagick->getImageBlob();
    }

    private function cacheKey(string $key, string|int $variant): string
    {
        // Cache keys may not contain certain characters, so hash the object key
        return sprintf('media_%s_%s', hash('xxh128', $key), $variant);
    }
}
