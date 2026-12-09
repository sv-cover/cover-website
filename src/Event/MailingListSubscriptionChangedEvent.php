<?php

namespace App\Event;

use App\DataIter\DataIterMailinglist;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched after someone (member or guest) was subscribed to or
 * unsubscribed from a mailing list.
 */
class MailingListSubscriptionChangedEvent extends Event
{
    public function __construct(
        public readonly DataIterMailinglist $list,
        public readonly ?string $email,
    ) {
    }
}
