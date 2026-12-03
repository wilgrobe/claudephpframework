<?php
// modules/feedback/Controllers/Admin/FeedbackAdminController.php
namespace Modules\Feedback\Controllers\Admin;

use Core\Auth\Auth;
use Core\Request;
use Core\Response;
use Core\Session;
use Core\Database\Database;
use Modules\Feedback\Services\TakedownRegistry;

/**
 * Admin queue for end-user feedback + testimonials. Route-gated by
 * RequireAdmin. Admins review feedback, reply to those who asked for a
 * response, and publish testimonials so they appear on the site.
 */
class FeedbackAdminController
{
    private Database $db;

    /**
     * The list filter a row action returns to (3 Dec 2026). The forms post the
     * filter they were on; only a known `?kind=` or `?status=` comes back, so
     * the field can never steer the redirect anywhere else.
     */
    public static function backQuery(mixed $raw): string
    {
        if (!is_string($raw) || !preg_match('/^\?(kind|status)=([a-z]+)\z/', $raw, $m)) return '';
        $allowed = $m[1] === 'kind'
            ? ['feedback', 'testimonial', 'issue', 'abuse']
            : ['new', 'reviewed', 'published', 'archived'];
        return in_array($m[2], $allowed, true) ? $raw : '';
    }

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    public function index(Request $request): Response
    {
        $kind   = in_array($request->query('kind'), ['feedback', 'testimonial', 'issue', 'abuse'], true) ? $request->query('kind') : null;
        $status = in_array($request->query('status'), ['new', 'reviewed', 'published', 'archived'], true) ? $request->query('status') : null;

        // Deep link from a notification/email: ?id=N opens that one report.
        // It overrides the kind/status filters, because the whole point is to
        // land on the report regardless of how it's since been triaged — a
        // report marked "reviewed" must not vanish from the link that announced
        // it.
        $only = (int) ($request->query('id') ?? 0);

        $where = []; $binds = [];
        if ($only > 0) {
            $where[] = 'id = ?'; $binds[] = $only;
            $kind = $status = null;
        } else {
            if ($kind !== null)   { $where[] = 'kind = ?';   $binds[] = $kind; }
            if ($status !== null) { $where[] = 'status = ?'; $binds[] = $status; }
        }

        // The issue-report columns arrived in a later migration, so select
        // them only when they exist — an admin queue that fatals on a site
        // that hasn't migrated yet would be a bad trade for a nicer list.
        $extra = $this->hasIssueColumns()
            ? ', intent, user_id, page_url, severity, context'
            : '';

        $sql = "SELECT id, kind, prompt, message, rating, is_anonymous, name, email, request_response, consent_display, status, created_at, responded_at{$extra}
                FROM feedback_submissions"
             . (!empty($where) ? ' WHERE ' . implode(' AND ', $where) : '')
             // Blocking issues first — they're the ones costing someone their day.
             . ' ORDER BY (status = \'new\') DESC, '
             . ($extra !== '' ? "(severity = 'blocking') DESC, " : '')
             . 'created_at DESC LIMIT 300';

        try { $rows = $this->db->fetchAll($sql, $binds); } catch (\Throwable) { $rows = []; }

        $counts = ['new' => 0, 'reviewed' => 0, 'published' => 0, 'archived' => 0, 'testimonial' => 0, 'issue' => 0, 'abuse' => 0];
        try {
            foreach ($this->db->fetchAll("SELECT status, COUNT(*) n FROM feedback_submissions GROUP BY status") as $c) {
                $counts[$c['status']] = (int) $c['n'];
            }
            foreach ($this->db->fetchAll("SELECT kind, COUNT(*) n FROM feedback_submissions GROUP BY kind") as $c) {
                if (isset($counts[$c['kind']])) $counts[$c['kind']] = (int) $c['n'];
            }
        } catch (\Throwable) {}

        return Response::view('feedback::admin.index', [
            'rows'       => $rows,
            'counts'     => $counts,
            'filterKind' => $kind,
            'filterStat' => $status,
            'filterId'   => $only > 0 ? $only : null,
            'user'       => Auth::getInstance()->user(),
            'widget'     => [
                'enabled'  => \Modules\Feedback\Services\IssueWidget::enabled(),
                'audience' => \Modules\Feedback\Services\IssueWidget::audience(),
                'launcher' => \Modules\Feedback\Services\IssueWidget::launcher(),
                'notify'   => \Modules\Feedback\Services\IssueWidget::notifyEmail(),
                // Read the raw setting, not notifySms() — the accessor returns
                // null when unset, and the field must show what is stored so
                // an operator can tell "off" from "saved but not arriving".
                'notifySms' => (string) setting('builder.feedback.notify_sms', ''),
                // Raw, not the accessor: the accessor falls back to the general
                // address, and the field must show what is STORED so "unset"
                // is distinguishable from "set to the same thing".
                'notifyAbuse' => (string) setting('builder.feedback.notify_abuse_email', ''),
                // Raw too: blank means "use the generic default", which the
                // field shows as its own placeholder.
                'intentExample'  => (string) setting('builder.feedback.widget.intent_example', ''),
                'outcomeExample' => (string) setting('builder.feedback.widget.outcome_example', ''),
            ],
        ]);
    }

    /**
     * Save the issue-widget settings from the card at the top of the queue.
     *
     * This lives here rather than in the settings module because the queue is
     * where an operator already goes to read reports — the switch that turns
     * reporting on belongs next to the reports it produces.
     */
    public function saveWidget(Request $request): Response
    {
        $audience = $request->post('audience') === 'everyone' ? 'everyone' : 'members';
        $launcher = in_array($request->post('launcher'), ['both', 'bubble', 'footer'], true)
            ? (string) $request->post('launcher') : 'both';
        $notify   = trim((string) ($request->post('notify_email') ?? ''));
        $notifyAbuse = trim((string) ($request->post('notify_abuse_email') ?? ''));
        $notifySms = trim((string) ($request->post('notify_sms') ?? ''));

        if ($notifyAbuse !== '' && !filter_var($notifyAbuse, FILTER_VALIDATE_EMAIL)) {
            Session::flash('error', 'That reported-content email doesn’t look right.');
            return Response::redirect('/admin/site-feedback?kind=abuse');
        }
        if ($notify !== '' && !filter_var($notify, FILTER_VALIDATE_EMAIL)) {
            Session::flash('error', 'That notification email doesn’t look right.');
            return Response::redirect('/admin/site-feedback?kind=issue');
        }

        // Store E.164, and refuse anything we cannot read as a number rather
        // than saving it. A bad address bounces visibly; a bad mobile number
        // just never arrives, and you would not find out until the alert you
        // were relying on failed to reach you.
        if ($notifySms !== '') {
            $normalised = \Modules\Feedback\Services\IssueWidget::normaliseNumber($notifySms);
            if ($normalised === null) {
                Session::flash('error', 'That mobile number doesn’t look right — use 10 digits, or start with + and the country code.');
                return Response::redirect('/admin/site-feedback?kind=issue');
            }
            $notifySms = $normalised;
        }

        try {
            $svc = new \Core\Services\SettingsService();
            $svc->set('builder.feedback.widget.enabled',  !empty($request->post('enabled')) ? '1' : '0', 'site');
            $svc->set('builder.feedback.widget.audience', $audience, 'site');
            $svc->set('builder.feedback.widget.launcher', $launcher, 'site');
            $svc->set('builder.feedback.notify_email',    $notify, 'site');
            $svc->set('builder.feedback.notify_abuse_email', $notifyAbuse, 'site');
            $svc->set('builder.feedback.notify_sms',      $notifySms, 'site');
            $svc->set('builder.feedback.widget.intent_example',  mb_substr(trim((string) ($request->post('intent_example') ?? '')), 0, 160), 'site');
            $svc->set('builder.feedback.widget.outcome_example', mb_substr(trim((string) ($request->post('outcome_example') ?? '')), 0, 160), 'site');
            Session::flash('success', 'Issue-reporting settings saved.');
        } catch (\Throwable $e) {
            Session::flash('error', 'Could not save: ' . $e->getMessage());
        }

        return Response::redirect('/admin/site-feedback?kind=issue');
    }

    /** Has the issue-report migration run on this site's database? */
    private function hasIssueColumns(): bool
    {
        static $has = null;
        if ($has !== null) return $has;
        try {
            $has = (int) $this->db->fetchColumn(
                "SELECT COUNT(*) FROM information_schema.columns
                  WHERE table_schema = DATABASE()
                    AND table_name = 'feedback_submissions'
                    AND column_name = 'context'"
            ) > 0;
        } catch (\Throwable) {
            $has = false;
        }
        return $has;
    }

    public function setStatus(Request $request): Response
    {
        $id     = (int) $request->param(0);
        $status = (string) $request->post('status');
        if (!in_array($status, ['new', 'reviewed', 'published', 'archived'], true)) {
            Session::flash('error', 'Invalid status.');
            return Response::redirect('/admin/site-feedback');
        }
        // Publishing is only meaningful for a testimonial the submitter consented to display.
        if ($status === 'published') {
            $row = $this->db->fetchOne("SELECT kind, consent_display FROM feedback_submissions WHERE id = ?", [$id]);
            if (!$row || $row['kind'] !== 'testimonial' || (int) $row['consent_display'] !== 1) {
                Session::flash('error', 'Only testimonials with display consent can be published.');
                return Response::redirect('/admin/site-feedback');
            }
        }
        try {
            $this->db->query(
                "UPDATE feedback_submissions SET status = ?, responded_at = CASE WHEN ? IN ('published','reviewed') THEN NOW() ELSE responded_at END WHERE id = ?",
                [$status, $status, $id]
            );
            Session::flash('success', 'Updated.');
        } catch (\Throwable $e) {
            Session::flash('error', 'Could not update: ' . $e->getMessage());
        }
        return Response::redirect('/admin/site-feedback' . self::backQuery($request->post('back')));
    }

    /**
     * Take a reported page offline, from the report itself.
     *
     * The whole point of the reporting path is that a bad page comes down fast.
     * Making the operator find the customer, find the product, find the widget
     * and untick a box is how "fast" turns into "tomorrow".
     *
     * Unpublishing rather than deleting: it clears published_at, so the page
     * 404s immediately (these pages are served no-store, so there is no cache to
     * wait out) while the row, its code and its history survive for whatever
     * conversation follows. Republishing is a deliberate act by the owner.
     */
    public function unpublishPage(Request $request): Response
    {
        $id  = (int) $request->param(0);
        $row = $this->db->fetchOne("SELECT kind, context FROM feedback_submissions WHERE id = ?", [$id]);
        if (!$row || $row['kind'] !== 'abuse') {
            Session::flash('error', 'That is not an abuse report.');
            return Response::redirect('/admin/site-feedback');
        }

        $ctx  = json_decode((string) ($row['context'] ?? ''), true) ?: [];

        // ⚠ The module that PUBLISHED the item takes it down, through the
        // TakedownHandler seam. This controller used to run
        // `UPDATE cp_newsletter_widgets …` itself — a table that exists on one
        // site — so every other site shipped a button that queried a table it
        // did not have.
        $take = TakedownRegistry::resolve((array) ($ctx['abuse'] ?? []));
        if ($take === null) {
            Session::flash('error', 'Nothing on this site can take that item down — handle it by hand.');
            return Response::redirect('/admin/site-feedback');
        }
        $label = $take['handler']->label();

        try {
            $take['handler']->unpublish($take['ref']);
            // Verified by reading it back rather than trusting the write: this is
            // the one action where believing it worked and being wrong is worst.
            if ($take['handler']->isPublished($take['ref']) !== false) {
                Session::flash('error', "The $label is still published — take it down manually.");
                return Response::redirect('/admin/site-feedback');
            }

            $this->db->query(
                "UPDATE feedback_submissions SET status = 'reviewed', responded_at = NOW() WHERE id = ?",
                [$id]
            );
            Session::flash('success', ucfirst($label) . ' taken offline.');
        } catch (\Throwable $e) {
            Session::flash('error', 'Could not take it down: ' . $e->getMessage());
        }
        return Response::redirect('/admin/site-feedback' . self::backQuery($request->post('back')));
    }

    public function delete(Request $request): Response
    {
        $id = (int) $request->param(0);
        try {
            $this->db->query("DELETE FROM feedback_submissions WHERE id = ?", [$id]);
            Session::flash('success', 'Deleted.');
        } catch (\Throwable $e) {
            Session::flash('error', 'Could not delete.');
        }
        return Response::redirect('/admin/site-feedback' . self::backQuery($request->post('back')));
    }
}
