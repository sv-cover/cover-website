<?php

namespace App\Event;

use App\DataIter\DataIterMember;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched after a member's email address was changed in the database.
 */
class MemberEmailChangedEvent extends Event
{
    public function __construct(
        public readonly DataIterMember $member,
        public readonly ?string $oldEmail,
        public readonly ?string $newEmail,
    ) {
    }
}
