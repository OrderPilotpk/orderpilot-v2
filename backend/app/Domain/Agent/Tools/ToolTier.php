<?php

namespace App\Domain\Agent\Tools;

enum ToolTier: string
{
    /** Reads tenant data; no side effects. */
    case Read = 'read';

    /** Records a non-transactional signal (e.g. staff follow-up); applied by the host after the turn. */
    case Signal = 'signal';

    /** Changes a backend-owned draft (cart, booking draft). Not enabled in Phase 1. */
    case Draft = 'draft';

    /** Commits a transaction. Never executed without server-verified consent. Not enabled in Phase 1. */
    case Commit = 'commit';
}
