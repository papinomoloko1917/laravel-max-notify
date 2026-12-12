<?php

namespace App\Services\CameraEvents;

enum IngestionResult
{
    case Accepted;
    case Ignored;
    case Invalid;
    case Conflict;
    case Unavailable;
}
