<?php

namespace App\Utils;

use App\Bridge\GoogleGroups;
use App\DataIter\DataIterMailinglist;
use App\DataIter\DataIterMember;
use App\DataModel\DataModelMailinglist;
use App\Exception\GoogleGroupsException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Lazy;

/**
 * Keeps the members of a Google group in line with the subscriptions of the
 * mailing list with the same address. The website stays the source of truth:
 * Google only gets the email addresses of the people subscribed.
 *
 * Only members with the MEMBER role are managed. Owners and managers of a
 * group are never removed, so they can be set up in Google by hand.
 */
class GoogleGroupsSync
{
    /** @var string[] Errors of pushes in this request, for showing to the user */
    private array $errors = [];

    public function __construct(
        private GoogleGroups $groups,
        private LoggerInterface $logger,
        #[Lazy] private DataModelMailinglist $listModel, // Lazy to prevent circular dependencies
    ) {
    }

    public function isEnabled(): bool
    {
        return $this->groups->isEnabled();
    }

    /**
     * Whether changes to this list should be pushed to Google.
     */
    public function isManaged(DataIterMailinglist $list): bool
    {
        return $this->groups->isManagedAddress($list['adres']);
    }

    /**
     * The email addresses that should be in the group: everyone who would
     * receive email sent to the list.
     *
     * @return string[] lower case, unique
     */
    public function getDesiredEmails(DataIterMailinglist $list): array
    {
        $emails = [];

        foreach ($list->get_subscriptions() as $subscription) {
            $email = self::normalize($subscription['email']);
            if ($email !== null)
                $emails[$email] = true;
        }

        return array_keys($emails);
    }

    /**
     * Work out what a full sync would change, without changing anything.
     *
     * @return array{add: string[], remove: string[], unchanged: int, managers: string[]}
     * @throws GoogleGroupsException when the group can't be synced
     */
    public function plan(DataIterMailinglist $list): array
    {
        $address = $list['adres'];

        if (!$this->isEnabled())
            throw new GoogleGroupsException(__('The website is not connected to Google Workspace.'));

        if (!$this->isManaged($list))
            throw new GoogleGroupsException(sprintf(
                __('The address %s is not in a domain the website may manage in Google (%s).'),
                $address,
                implode(', ', $this->groups->getDomains())
            ));

        if (!$this->groups->groupExists($address))
            throw new GoogleGroupsException(sprintf(
                __('There is no Google group with the address %s. Create the group in Google Workspace first.'),
                $address
            ));

        $desired = array_fill_keys($this->getDesiredEmails($list), true);

        $current = [];
        $managers = [];
        foreach ($this->groups->getMembers($address) as $member) {
            // Members of type CUSTOMER ("everyone in the organisation") have no address
            if ($member['email'] === '')
                continue;

            if ($member['role'] === 'MEMBER')
                $current[$member['email']] = true;
            else
                $managers[$member['email']] = true;
        }

        $add = array_keys(array_diff_key($desired, $current, $managers));
        $remove = array_keys(array_diff_key($current, $desired));
        sort($add);
        sort($remove);

        return [
            'add' => $add,
            'remove' => $remove,
            'unchanged' => count(array_intersect_key($current, $desired)),
            'managers' => array_keys($managers),
        ];
    }

    /**
     * Make the group's members match the list's subscriptions.
     *
     * @return array{plan: array, added: string[], removed: string[], failed: array<string, string>}
     * @throws GoogleGroupsException when the group can't be synced
     */
    public function sync(DataIterMailinglist $list): array
    {
        $plan = $this->plan($list);
        $address = $list['adres'];

        $added = $this->groups->addMembers($address, $plan['add']);
        $removed = $this->groups->removeMembers($address, $plan['remove']);

        $result = [
            'plan' => $plan,
            // An address someone else just added counts as added
            'added' => array_merge($added['done'], $added['skipped']),
            'removed' => array_merge($removed['done'], $removed['skipped']),
            'failed' => $added['failed'] + $removed['failed'],
        ];

        $this->logger->info('Synced mailing list {address} with Google: {added} added, {removed} removed, {failed} failed', [
            'address' => $address,
            'added' => count($result['added']),
            'removed' => count($result['removed']),
            'failed' => count($result['failed']),
        ]);

        return $result;
    }

    /**
     * Push the state of one address on a list to its Google group: add it if
     * it should receive the list's email, remove it otherwise.
     *
     * Never throws: the change on the website already happened, so errors are
     * logged and kept for takeErrors().
     */
    public function pushEmail(DataIterMailinglist $list, ?string $email): void
    {
        $email = self::normalize($email);

        if ($email === null || !$this->isManaged($list))
            return;

        try {
            // Someone can be on a list more than once (e.g. as member and as guest),
            // so check the list as a whole instead of trusting the single change.
            if (in_array($email, $this->getDesiredEmails($list), true))
                $this->groups->addMember($list['adres'], $email);
            else
                $this->groups->removeMember($list['adres'], $email);
        } catch (\Throwable $e) {
            $this->logger->error('Could not update Google group {address} for {email}: {message}', [
                'address' => $list['adres'],
                'email' => $email,
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);
            $this->errors[] = sprintf(
                __('The change was saved, but the Google group %s could not be updated: %s'),
                $list['adres'],
                $e->getMessage()
            );
        }
    }

    /**
     * Replace a member's old address by their new one in the groups of all
     * lists they are on.
     */
    public function pushEmailChange(DataIterMember $member, ?string $oldEmail, ?string $newEmail): void
    {
        if (!$this->isEnabled())
            return;

        foreach ($this->listModel->get_for_member($member) as $list) {
            if (!$list['subscribed'] || !$this->isManaged($list))
                continue;

            $this->pushEmail($list, $oldEmail);
            $this->pushEmail($list, $newEmail);
        }
    }

    /**
     * Errors of pushes since the last call. Pushes don't fail the request, so
     * controllers can use this to tell the user something went wrong.
     *
     * @return string[]
     */
    public function takeErrors(): array
    {
        $errors = $this->errors;
        $this->errors = [];
        return $errors;
    }

    private static function normalize(?string $email): ?string
    {
        $email = strtolower(trim((string) $email));
        return ($email === '' || !str_contains($email, '@')) ? null : $email;
    }
}
