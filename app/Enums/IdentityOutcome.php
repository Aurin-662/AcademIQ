<?php

namespace App\Enums;

enum IdentityOutcome: string
{
    case Match = 'MATCH';
    case NoMatch = 'NO MATCH';
    case Retry = 'RETRY';
    case NotChecked = 'NOT CHECKED';
}
