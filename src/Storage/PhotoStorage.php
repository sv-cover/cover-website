<?php

namespace App\Storage;

use App\Exception\NotFoundException;
use AsyncAws\Core\Exception\Http\ClientException;
use AsyncAws\S3\Input\GetObjectRequest;
use AsyncAws\S3\Input\PutObjectRequest;
use AsyncAws\S3\S3Client;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Stores the original photos of photo books in an S3-compatible object storage
 * (Hetzner Object Storage in production, LocalStack for development).
 *
 * Object keys are what the `fotos.filepath` column contains.
 */
class PhotoStorage
{
    private ?S3Client $client = null;

    /** @var string[] Temporary files created by downloadToTempFile() */
    private array $tempFiles = [];

    private string $bucket;
    private string $region;
    private string $endpoint;
    private string $accessKey;
    private string $secretKey;
    private bool $pathStyle;

    public function __construct(
        ?string $bucket,
        ?string $region,
        ?string $endpoint,
        ?string $accessKey,
        ?string $secretKey,
        ?bool $pathStyle,
        private ?HttpClientInterface $httpClient = null,
    ) {
        // Empty environment variables arrive as null
        $this->bucket = (string) $bucket;
        $this->region = (string) $region;
        $this->endpoint = (string) $endpoint;
        $this->accessKey = (string) $accessKey;
        $this->secretKey = (string) $secretKey;
        $this->pathStyle = (bool) $pathStyle;
    }

    public function __destruct()
    {
        foreach ($this->tempFiles as $path)
            @unlink($path);
    }

    public function getBucket(): string
    {
        return $this->bucket;
    }

    public function getClient(): S3Client
    {
        if (empty($this->bucket))
            throw new \LogicException('Photo storage is not configured. Set APP_PHOTOS_S3_BUCKET and related variables.');

        if (!isset($this->client)) {
            $config = [
                'region' => $this->region ?: 'us-east-1',
                'pathStyleEndpoint' => $this->pathStyle,
                // S3-compatible services (Hetzner, LocalStack) do not all support aws-chunked bodies
                'sendChunkedBody' => false,
            ];

            if (!empty($this->endpoint))
                $config['endpoint'] = $this->endpoint;

            if (!empty($this->accessKey)) {
                $config['accessKeyId'] = $this->accessKey;
                $config['accessKeySecret'] = $this->secretKey;
            }

            $this->client = new S3Client($config, null, $this->httpClient);
        }

        return $this->client;
    }

    public function exists(string $key): bool
    {
        return $this->getClient()
            ->objectExists(['Bucket' => $this->bucket, 'Key' => $key])
            ->isSuccess();
    }

    /**
     * @return array{size: int, last_modified: ?\DateTimeImmutable, content_type: ?string}
     */
    public function stat(string $key): array
    {
        try {
            $result = $this->getClient()->headObject(['Bucket' => $this->bucket, 'Key' => $key]);
            return [
                'size' => (int) $result->getContentLength(),
                'last_modified' => $result->getLastModified(),
                'content_type' => $result->getContentType(),
            ];
        } catch (ClientException $e) {
            if ($e->getResponse()->getStatusCode() === 404)
                throw new NotFoundException("Could not find photo {$key} in storage", $e);
            throw $e;
        }
    }

    /**
     * Fetch the sizes of many objects concurrently. Missing objects are left out.
     *
     * @param string[] $keys
     * @return array<string,int> key => size in bytes
     */
    public function sizes(array $keys): array
    {
        $client = $this->getClient();

        // AsyncAws results are lazy: creating them all first lets the requests run in parallel.
        $results = [];
        foreach (array_unique($keys) as $key)
            $results[$key] = $client->headObject(['Bucket' => $this->bucket, 'Key' => $key]);

        $sizes = [];
        foreach ($results as $key => $result) {
            try {
                $sizes[$key] = (int) $result->getContentLength();
            } catch (ClientException $e) {
                if ($e->getResponse()->getStatusCode() !== 404)
                    throw $e;
            }
        }

        return $sizes;
    }

    public function read(string $key): string
    {
        try {
            return $this->getObject($key)->getBody()->getContentAsString();
        } catch (ClientException $e) {
            if (in_array($e->getResponse()->getStatusCode(), [403, 404]))
                throw new NotFoundException("Could not find photo {$key} in storage", $e);
            throw $e;
        }
    }

    /**
     * @return resource
     */
    public function readStream(string $key)
    {
        try {
            return $this->getObject($key)->getBody()->getContentAsResource();
        } catch (ClientException $e) {
            if (in_array($e->getResponse()->getStatusCode(), [403, 404]))
                throw new NotFoundException("Could not find photo {$key} in storage", $e);
            throw $e;
        }
    }

    /**
     * Download an object to a temporary file, e.g. for exif_read_data(). The
     * file is removed again at the end of the request.
     */
    public function downloadToTempFile(string $key): string
    {
        $path = tempnam(sys_get_temp_dir(), 'photo_');
        $this->tempFiles[] = $path;

        $source = $this->readStream($key);
        $target = fopen($path, 'wb');
        stream_copy_to_stream($source, $target);
        fclose($target);
        fclose($source);

        return $path;
    }

    /**
     * @param string|resource $body
     */
    public function write(string $key, $body, ?string $contentType = null): void
    {
        $input = ['Bucket' => $this->bucket, 'Key' => $key, 'Body' => $body];

        if ($contentType)
            $input['ContentType'] = $contentType;

        $this->getClient()->putObject($input)->resolve();
    }

    public function delete(string $key): void
    {
        $this->getClient()->deleteObject(['Bucket' => $this->bucket, 'Key' => $key])->resolve();
    }

    /**
     * Create a URL a browser can PUT a file to directly. The Content-Type is not
     * part of the signature, so don't trust the uploaded file: check it after uploading.
     */
    public function presignUpload(string $key, string $contentType, string $expires = '+1 hour'): string
    {
        $input = new PutObjectRequest([
            'Bucket' => $this->bucket,
            'Key' => $key,
            'ContentType' => $contentType,
        ]);

        return $this->getClient()->presign($input, new \DateTimeImmutable($expires));
    }

    private function getObject(string $key)
    {
        $result = $this->getClient()->getObject(new GetObjectRequest([
            'Bucket' => $this->bucket,
            'Key' => $key,
        ]));
        $result->resolve();
        return $result;
    }
}
