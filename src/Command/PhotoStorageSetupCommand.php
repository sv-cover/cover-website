<?php

namespace App\Command;

use App\Storage\PhotoStorage;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:photos:setup-storage',
    description: 'Create the photo bucket if needed and allow browser uploads from the website (CORS).',
)]
class PhotoStorageSetupCommand extends Command
{
    public function __construct(
        private PhotoStorage $storage,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'origins',
                InputArgument::IS_ARRAY | InputArgument::REQUIRED,
                'Origins of the website that may upload photos, e.g. https://www.svcover.nl or http://localhost:8000',
            )
            ->addOption('create-bucket', null, InputOption::VALUE_NONE, 'Create the bucket if it does not exist (useful with LocalStack)')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $client = $this->storage->getClient();
        $bucket = $this->storage->getBucket();

        if ($input->getOption('create-bucket')) {
            if ($client->bucketExists(['Bucket' => $bucket])->isSuccess()) {
                $io->note("Bucket {$bucket} already exists.");
            } else {
                $client->createBucket(['Bucket' => $bucket])->resolve();
                $io->success("Created bucket {$bucket}.");
            }
        }

        $origins = $input->getArgument('origins');

        $client->putBucketCors([
            'Bucket' => $bucket,
            'CORSConfiguration' => [
                'CORSRules' => [
                    [
                        'AllowedOrigins' => $origins,
                        'AllowedMethods' => ['PUT'],
                        'AllowedHeaders' => ['Content-Type'],
                        'ExposeHeaders' => ['ETag'],
                        'MaxAgeSeconds' => 3600,
                    ],
                ],
            ],
        ])->resolve();

        $io->success(sprintf('Browser uploads to %s are allowed from: %s', $bucket, implode(', ', $origins)));

        return Command::SUCCESS;
    }
}
