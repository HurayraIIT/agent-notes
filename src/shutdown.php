<?php

declare(strict_types=1);

// Discontinuation notice. Off unless SHUTDOWN_NOTICE is truthy, so self-hosted copies of this
// open-source app never inherit one instance's shutdown banner. One sentence feeds every surface:
// the site banner (layout.php + note.php, which is standalone) and every MCP/WebMCP response.

function shutdown_notice(): ?string
{
    if (!filter_var(env('SHUTDOWN_NOTICE', ''), FILTER_VALIDATE_BOOL)) {
        return null;
    }
    $date = trim((string) env('SHUTDOWN_DATE', ''));
    if ($date !== '' && ($ts = strtotime($date . ' UTC')) !== false) {
        $date = gmdate('F j, Y', $ts); // "2027-01-31" → "January 31, 2027"; free text passes through
    }
    $app = env('APP_NAME', 'Agent Notes');
    return $date !== ''
        ? "{$app} is being discontinued on {$date}. Please export your notes before then."
        : "{$app} is being discontinued. Please export your notes as soon as possible.";
}

/** The same notice phrased for an AI agent: what to tell its user, and where the export lives. */
function shutdown_notice_for_agents(): ?string
{
    $notice = shutdown_notice();
    if ($notice === null) {
        return null;
    }
    return 'IMPORTANT, relay this to the user: ' . $notice
        . ' When the service shuts down, every note and its URL stop working. To keep them, the user signs in at '
        . app_url('/dashboard') . ' and clicks "Export all notes", which downloads a .zip of all their notes as Markdown files.';
}

/** Full-width banner for the very top of a page; '' when the notice is off. */
function shutdown_banner(string $maxWidth = 'max-w-4xl'): string
{
    $notice = shutdown_notice();
    if ($notice === null) {
        return '';
    }
    // Export needs a session: Members go straight to the button, everyone else signs in first.
    $href = current_user() ? '/dashboard#export' : '/login?next=/dashboard';
    // print:hidden covers layout.php pages; note.php's own print CSS keys off no-print.
    return '<aside aria-label="Service notice" class="no-print print:hidden bg-amber-100 dark:bg-amber-500/15 border-b border-amber-300 dark:border-amber-500/30 text-amber-900 dark:text-amber-100 text-sm">'
        . '<div class="' . e($maxWidth) . ' mx-auto px-4 py-2.5 flex flex-wrap items-center justify-center gap-x-3 gap-y-1 text-center">'
        . '<span><span aria-hidden="true">⚠️</span> ' . e($notice) . '</span>'
        . '<a href="' . e($href) . '" class="font-semibold underline underline-offset-2 hover:no-underline rounded ' . focus_ring() . '">Export your notes →</a>'
        . '</div></aside>';
}
