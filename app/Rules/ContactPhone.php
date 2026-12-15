<?php

declare(strict_types=1);

namespace App\Rules;

final class ContactPhone
{
    // Allow display separators without stripping unexpected characters.
    public const RULE = 'regex:/\A\+?(?:[ ().\x{00a0}\x{202f}-]*[0-9]){7,15}[ ().\x{00a0}\x{202f}-]*\z/u';
}
