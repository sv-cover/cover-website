<?php

namespace App\Command;

use App\Legacy\Database\DatabasePDO;
use App\Storage\PhotoStorage;
use App\Utils\PhotoBookUtils;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\MimeTypes;

/**
 * Copies the originals of all photos from the old photos directory to the
 * object storage. The object keys are the existing `fotos.filepath` values,
 * so the database does not change. Safe to run more than once: photos that
 * are already in the storage are skipped.
 */
#[AsCommand(
    name: 'app:photos:migrate-to-storage',
    description: 'Copy photo originals from APP_PHOTOS_DIR to the object storage.',
)]
class PhotoStorageMigrateCommand extends Command
{
    public function __construct(
        private DatabasePDO $db,
        private PhotoStorage $storage,
        #[Autowire('%app.photos_dir%')] private ?string $photosDir,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('directory', 'd', InputOption::VALUE_REQUIRED, 'Photos directory, defaults to APP_PHOTOS_DIR')
            ->addOption('book', 'b', InputOption::VALUE_REQUIRED, 'Only migrate the photos of this book id')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only report what would be uploaded')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $directory = $input->getOption('directory') ?: $this->photosDir;
        $dryRun = $input->getOption('dry-run');

        if (empty($directory) || !is_dir($directory)) {
            $io->error('Set APP_PHOTOS_DIR or pass --directory with the old photos directory.');
            return Command::FAILURE;
        }

        if ($input->getOption('book'))
            $keys = $this->db->query_column('SELECT DISTINCT filepath FROM fotos WHERE boek = :book ORDER BY filepath', 0, [':book' => (int) $input->getOption('book')]);
        else
            $keys = $this->db->query_column('SELECT DISTINCT filepath FROM fotos ORDER BY filepath');

        $mimeTypes = MimeTypes::getDefault();
        $counts = ['uploaded' => 0, 'skipped' => 0, 'missing' => 0, 'failed' => 0];
        $missing = [];

        $io->progressStart(count($keys));

        foreach ($keys as $key) {
            $io->progressAdvance();
            $path = PhotoBookUtils::path_concat($directory, $key);

            if (!is_file($path)) {
                $counts['missing']++;
                $missing[] = $key;
                continue;
            }

            try {
                if ($this->storage->exists($key)) {
                    $counts['skipped']++;
                    continue;
                }

                if (!$dryRun) {
                    $stream = fopen($path, 'rb');
                    $this->storage->write($key, $stream, $mimeTypes->guessMimeType($path));
                    if (is_resource($stream))
                        fclose($stream);
                }

                $counts['uploaded']++;
            } catch (\Exception $e) {
                $counts['failed']++;
                $io->warning("{$key}: {$e->getMessage()}");
            }
        }

        $io->progressFinish();

        if (count($missing) > 0 && $output->isVerbose())
            $io->listing($missing);

        $io->table(
            ['Uploaded' . ($dryRun ? ' (dry run)' : ''), 'Already in storage', 'Missing on disk', 'Failed'],
            [[$counts['uploaded'], $counts['skipped'], $counts['missing'], $counts['failed']]],
        );

        return $counts['failed'] > 0 ? Command::FAILURE : Command::SUCCESS;
    }
}
