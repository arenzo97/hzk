<?php

declare(strict_types=1);

namespace App\Portal\Sections;

enum InviteResult
{
    /** A new account was created and an invite sent. */
    case Invited;

    /** An existing account was added to the section. */
    case Added;

    case AlreadyMember;
}
