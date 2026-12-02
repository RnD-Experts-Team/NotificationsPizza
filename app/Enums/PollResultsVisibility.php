<?php

namespace App\Enums;

/** When a poll's counts are shown to ordinary users. Admin reports always see them. */
enum PollResultsVisibility: string
{
    case Always = 'always';
    case AfterVote = 'after_vote';
    case AfterClose = 'after_close';
    case Hidden = 'hidden';
}
