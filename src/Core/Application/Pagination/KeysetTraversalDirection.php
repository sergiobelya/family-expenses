<?php

namespace App\Core\Application\Pagination;

enum KeysetTraversalDirection: string
{
    case FORWARD = 'forward';
    case BACKWARD = 'backward';
}
