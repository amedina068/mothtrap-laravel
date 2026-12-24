<?php

declare(strict_types=1);

namespace Mothtrap\Laravel\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;

final class Member extends User
{
    protected $table = 'members';
}
