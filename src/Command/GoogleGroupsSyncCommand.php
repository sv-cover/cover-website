<?php

namespace App\Command;

use App\DataModel\DataModelMailinglist;
use App\Exception\GoogleGroupsException;
use App\Utils\GoogleGroupsSync;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:mailing-lists:google-sync', description: 'Sync mailing list subscriptions to Google groups')]
class GoogleGroupsSyncCommand extends Command
{
    public function __construct(
        private DataModelMailinglist $listModel,
        private GoogleGroupsSync $sync,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->setHelp('Makes the members of the Google group with the same address as a mailing list match its subscriptions. Lists without a Google group are reported and skipped.')
            ->addArgument('lists', InputArgument::IS_ARRAY, 'IDs or addresses of the mailing lists')
            ->addOption('all', null, InputOption::VALUE_NONE, 'Sync all lists the website may manage in Google')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would change')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->sync->isEnabled()) {
            $io->error('Google Groups is not configured: set GOOGLE_GROUPS_CREDENTIALS and GOOGLE_GROUPS_ADMIN.');
            return Command::FAILURE;
        }

        if ($input->getOption('all'))
            $lists = array_filter($this->listModel->get(), [$this->sync, 'isManaged']);
        else
            $lists = array_map(function ($key) {
                $list = ctype_digit($key) ? $this->listModel->get_iter((int) $key) : $this->listModel->get_iter_by_address($key);
                if (!$list)
                    throw new \InvalidArgumentException(sprintf('No mailing list %s', $key));
                return $list;
            }, $input->getArgument('lists'));

        if (empty($lists)) {
            $io->warning('No lists to sync. Pass list IDs or addresses, or --all.');
            return Command::INVALID;
        }

        $dryRun = $input->getOption('dry-run');
        $failed = false;

        foreach ($lists as $list) {
            $io->section(sprintf('%s <%s>', $list['naam'], $list['adres']));

            try {
                if ($dryRun) {
                    $plan = $this->sync->plan($list);
                    $io->text(sprintf('%d unchanged, %d to add, %d to remove', $plan['unchanged'], count($plan['add']), count($plan['remove'])));
                    foreach ($plan['add'] as $email)
                        $io->text('<info>+</info> ' . $email);
                    foreach ($plan['remove'] as $email)
                        $io->text('<comment>-</comment> ' . $email);
                } else {
                    $result = $this->sync->sync($list);
                    $io->text(sprintf('%d added, %d removed', count($result['added']), count($result['removed'])));
                    foreach ($result['failed'] as $email => $message) {
                        $io->text('<error>failed</error> ' . $email . ': ' . $message);
                        $failed = true;
                    }
                }
            } catch (GoogleGroupsException $e) {
                $io->text('<error>' . $e->getMessage() . '</error>');
                $failed = true;
            }
        }

        return $failed ? Command::FAILURE : Command::SUCCESS;
    }
}
