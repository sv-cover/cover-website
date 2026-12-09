<?php

namespace App\EventListener;

use App\Event\MailingListSubscriptionChangedEvent;
use App\Event\MemberEmailChangedEvent;
use App\Utils\GoogleGroupsSync;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Pushes changes to mailing list subscriptions and member email addresses to
 * the matching Google groups.
 */
class GoogleGroupsListener
{
    public function __construct(
        private GoogleGroupsSync $sync,
    ) {
    }

    #[AsEventListener]
    public function onSubscriptionChanged(MailingListSubscriptionChangedEvent $event): void
    {
        $this->sync->pushEmail($event->list, $event->email);
    }

    #[AsEventListener]
    public function onMemberEmailChanged(MemberEmailChangedEvent $event): void
    {
        $this->sync->pushEmailChange($event->member, $event->oldEmail, $event->newEmail);
    }
}
