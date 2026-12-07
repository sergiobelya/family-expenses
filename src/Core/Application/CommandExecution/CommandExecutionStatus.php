<?php

namespace App\Core\Application\CommandExecution;

enum CommandExecutionStatus: string
{
    case PENDING = 'pending';
    case SUCCEEDED = 'succeeded';
    case FAILED = 'failed';
}
