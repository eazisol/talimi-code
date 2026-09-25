<?php

namespace App\Enums;

enum LectureStatus: string
{
    case Uploaded = 'uploaded';
    case Queued = 'queued';
    case Transcribing = 'transcribing';
    case Summarizing = 'summarizing';
    case Ready = 'ready';
    case Failed = 'failed';
}
