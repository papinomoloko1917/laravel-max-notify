<?php

namespace App\Services\DahuaCgi;

enum ListenerAction: string
{
    case Start = 'start';
    case Stop = 'stop';
    case Restart = 'restart';
    case Diagnose = 'diagnose';
    case End = 'end';
    case Check = 'check';
}
