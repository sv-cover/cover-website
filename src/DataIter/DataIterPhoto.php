<?php

namespace App\DataIter;

use App\Exception\NotFoundException;
use App\Legacy\Database\DataIter;
use App\Storage\PhotoStorage;

class DataIterPhoto extends DataIter
{
    const EXIF_ORIENTATION_180 = 3;
    const EXIF_ORIENTATION_90_RIGHT = 6;
    const EXIF_ORIENTATION_90_LEFT = 8;

    const LANDSCAPE = 'landscape';
    const PORTRAIT = 'portrait';
    const SQUARE = 'square';

    private $_scope = null; // Photo book in which this photo is currently viewed.

    static public function fields()
    {
        return [
            'id',
            'boek',
            'beschrijving',
            'filepath',
            'filehash',
            'width',
            'height',
            'created_on',
            'added_on',
            'sort_index'
        ];
    }

    public function get_size()
    {
        return array($this->get('width'), $this->get('height'));
    }

    public function get_scaled_size($max_width = null, $max_height = null)
    {
        $size = $this->get_size();

        if ($size[0] == 0 || $size[1] == 0)
            return [null, null, null];

        if ($max_width) {
            $width = $max_width;
            $height = round($max_width * ($size[1] / $size[0]));
        }

        if (!$max_width || ($max_height && $height > $max_height)) {
            $height = $max_height;
            $width = round($max_height * ($size[0] / $size[1]));
        }

        return array($width, $height, $width / $size[0]);
    }

    public function get_orientation()
    {
        list($width, $height) = $this->get_size();

        if ($width == $height)
            return self::SQUARE;
        if ($width > $height)
            return self::LANDSCAPE;
        else
            return self::PORTRAIT;
    }

    public function get_faces()
    {
        return $this->model->get_faces_for_photo($this);
    }

    public function get_comments()
    {
        return $this->model->get_comments_for_photo($this);
    }

    public function get_likes()
    {
        return $this->model->get_likes_for_photo($this);
    }

    /** Path of a local copy of the original, only downloaded when needed. */
    private ?string $_local_path = null;

    public function compute_size()
    {
        if ($exif_data = $this->get_exif_data()) {
            $size = [
                'width' => $exif_data['COMPUTED']['Width'],
                'height' => $exif_data['COMPUTED']['Height']
            ];

            if (isset($exif_data['Orientation'])
                && ($exif_data['Orientation'] == self::EXIF_ORIENTATION_90_LEFT
                    || $exif_data['Orientation'] == self::EXIF_ORIENTATION_90_RIGHT))
                list($size['width'], $size['height']) = [$size['height'], $size['width']];

            return $size;
        }
        else if ($size = @getimagesize($this->get_local_path()))
            return [
                'width' => $size[0],
                'height' => $size[1]
            ];
        else
            throw new \RuntimeException("Could not determine image dimensions of photo {$this->get('filepath')}");
    }

    public function compute_hash()
    {
        return hash_file('CRC32', $this->get_local_path(), false);
    }

    public function compute_created_on_timestamp()
    {
        $exif_data = $this->get_exif_data();

        if (!$exif_data || (!isset($exif_data['DateTimeOriginal']) && !isset($exif_data['FileDateTime'])))
            return date('Y-m-d H:i:s');

        // FileDateTime of a downloaded copy is the download time, so prefer the EXIF date
        return date('Y-m-d H:i:s', isset($exif_data['DateTimeOriginal'])
            ? strtotime($exif_data['DateTimeOriginal'])
            : $exif_data['FileDateTime']);
    }

    public function original_has_changed()
    {
        return $this->compute_hash() == $this->get('filehash');
    }

    public function get_book()
    {
        return $this->model->get_book($this->get('boek'));
    }

    public function get_storage(): PhotoStorage
    {
        return $this->model->photoStorage;
    }

    /** The key of the original in the object storage. */
    public function get_storage_key(): string
    {
        return $this->get('filepath');
    }

    /**
     * Download the original to a temporary file (once per request) for functions
     * that need a local file, like exif_read_data().
     *
     * @throws NotFoundException if the original is missing from the storage.
     */
    public function get_local_path(): string
    {
        if ($this->_local_path === null)
            $this->_local_path = $this->get_storage()->downloadToTempFile($this->get_storage_key());

        return $this->_local_path;
    }

    /**
     * Read the original image.
     *
     * @throws NotFoundException if the original is missing from the storage.
     */
    public function read_original(): string
    {
        if ($this->_local_path !== null)
            return file_get_contents($this->_local_path);

        return $this->get_storage()->read($this->get_storage_key());
    }

    /**
     * @return resource
     * @throws NotFoundException if the original is missing from the storage.
     */
    public function read_original_stream()
    {
        return $this->get_storage()->readStream($this->get_storage_key());
    }

    public function file_exists()
    {
        return $this->get_storage()->exists($this->get_storage_key());
    }

    public function get_exif_data()
    {
        return @exif_read_data($this->get_local_path());
    }

    public function get_file_size()
    {
        return $this->get_storage()->stat($this->get_storage_key())['size'];
    }

    public function get_scope()
    {
        return $this->_scope ?: $this['book'];
    }

    public function set_scope(DataIterPhotobook $book)
    {
        if (!$book->has_photo($this))
            throw new \LogicException('Book assigned as scope says it does not contain this photo');

        $this->_scope = $book;
    }
}

