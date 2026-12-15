<?php

declare(strict_types=1);

namespace App\Portal\Sections;

use RuntimeException;

class LastAdminException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('You are the only admin of this section. Make someone else an admin first.');
    }
}
