<?php

namespace App\Command;

use App\Legacy\Database\DatabasePDO;
use App\Storage\MediaStorage;
use App\Storage\PhotoStorage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Copies the images of pages, partners and events from the filemanager to the
 * object storage, and points the database at the copies. Each filemanager file
 * is copied once to media/filemanager/<old path>, even when several rows use it.
 * Safe to run more than once: migrated rows no longer contain filemanager paths.
 */
#[AsCommand(
    name: 'app:media:migrate-from-filemanager',
    description: 'Copy page, partner and event images from the filemanager to the object storage.',
)]
class MediaMigrateFromFilemanagerCommand extends Command
{
    /** Table => image columns */
    const COLUMNS = [
        'pages' => ['cover_image_url'],
        'partners' => ['logo_url', 'logo_dark_url'],
        'agenda' => ['image_url'],
    ];

    const TYPES = MediaStorage::IMAGE_TYPES + MediaStorage::SVG_TYPES;

    public function __construct(
        private DatabasePDO $db,
        private PhotoStorage $storage,
        private HttpClientInterface $httpClient,
        #[Autowire('%app.filemanager_root%')] private string $filemanagerUrl,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only report what would be migrated');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = $input->getOption('dry-run');

        // Collect every filemanager path in use
        $paths = [];
        foreach (self::COLUMNS as $table => $columns)
            foreach ($columns as $column)
                foreach ($this->db->query_column("SELECT DISTINCT {$column} FROM {$table} WHERE {$column} <> ''") as $value)
                    if (!MediaStorage::isMediaKey($value))
                        $paths[$value] = true;

        $paths = array_keys($paths);
        $io->text(sprintf('%d filemanager images in use.', count($paths)));

        $counts = ['migrated' => 0, 'failed' => 0];
        $failed = [];

        $io->progressStart(count($paths));

        foreach ($paths as $path) {
            $io->progressAdvance();
            $key = MediaStorage::PREFIX . 'filemanager/' . ltrim($path, '/');

            try {
                if (!$dryRun) {
                    if (!$this->storage->exists($key))
                        $this->copy($path, $key);

                    foreach (self::COLUMNS as $table => $columns)
                        foreach ($columns as $column)
                            $this->db->execute(
                                "UPDATE {$table} SET {$column} = :key WHERE {$column} = :path",
                                [':key' => $key, ':path' => $path],
                            );
                }

                $counts['migrated']++;
            } catch (\Exception $e) {
                $counts['failed']++;
                $failed[] = "{$path}: {$e->getMessage()}";
            }
        }

        $io->progressFinish();

        if (count($failed) > 0) {
            $io->warning('These images could not be migrated and still use the filemanager:');
            $io->listing($failed);
        }

        $io->table(
            ['Migrated' . ($dryRun ? ' (dry run)' : ''), 'Failed'],
            [[$counts['migrated'], $counts['failed']]],
        );

        return $counts['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    private function copy(string $path, string $key): void
    {
        $url = rtrim($this->filemanagerUrl, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($path, '/'))));
        $response = $this->httpClient->request('GET', $url);

        if ($response->getStatusCode() !== 200)
            throw new \RuntimeException("Filemanager returned HTTP {$response->getStatusCode()}");

        $contents = $response->getContent();
        $type = (new \finfo(\FILEINFO_MIME_TYPE))->buffer($contents);

        if (str_ends_with(strtolower($path), '.svg') && in_array($type, ['image/svg', 'text/xml', 'application/xml', 'text/plain']))
            $type = 'image/svg+xml';

        if (!isset(self::TYPES[$type]))
            throw new \RuntimeException("Not a supported image ({$type})");

        $this->storage->write($key, $contents, $type);
    }
}
