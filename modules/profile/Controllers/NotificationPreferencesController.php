<?php
// modules/profile/Controllers/NotificationPreferencesController.php
namespace Modules\Profile\Controllers;

use Core\Auth\Auth;
use Core\Request;
use Core\Response;
use Core\Services\NotificationService;

/**
 * /profile/notifications — per-channel notification preferences UI.
 *
 * The grid renders one row per type from NotificationService::TYPES
 * with one toggle per supported channel. Adding a new entry to TYPES
 * makes it appear here automatically. Defaults are "on" until the user
 * explicitly toggles a channel off.
 *
 * Save flow uses INSERT ... ON DUPLICATE KEY UPDATE per cell so a slow
 * page load + concurrent toggle don't lose later writes - each cell
 * write is its own DB statement, idempotent.
 */
class NotificationPreferencesController
{
    private Auth                $auth;
    private NotificationService $notif;

    public function __construct()
    {
        $this->auth  = Auth::getInstance();
        $this->notif = new NotificationService();
    }

    public function show(Request $request): Response
    {
        $sections = [];
        foreach ($this->sections() as $key => $sec) {
            try { $sections[] = ($sec['render'])((int) $this->auth->id()); }
            catch (\Throwable $e) { error_log("[notification settings] section $key: " . $e->getMessage()); }
        }
        return Response::view('profile::notification_preferences', [
            'types'    => NotificationService::types(),
            'prefs'    => $this->notif->preferencesFor((int) $this->auth->id()),
            'user'     => $this->auth->user(),
            'sections' => $sections,   // HTML from modules (DeliverySettings::registerSection)
        ]);
    }

    public function save(Request $request): Response
    {
        $uid = (int) $this->auth->id();
        $posted = (array) $request->post('prefs', []);
        $this->notif->setPreferences($uid, $posted);

        foreach ($this->sections() as $sec) ($sec['save'])($uid, (array) $request->post());

        $this->auth->auditLog('user.notification_prefs_save', 'users', $uid);
        return Response::redirect('/profile/notifications')
            ->withFlash('success', 'Notification preferences saved.');
    }

    private function sections(): array
    {
        $c = \Modules\Notifications\Services\DeliverySettings::class;
        return is_callable([$c, 'sections']) ? $c::sections() : [];
    }
}
