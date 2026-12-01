<?php
// core/Services/MailService.php
namespace Core\Services;

use Core\Contracts\MailDriver;
use Core\Database\Database;
use Core\Services\IntegrationConfig;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as PHPMailerException;

/**
 * MailService — sends email via configured SMTP or API integrations.
 *
 * All config now lives in .env. The driver selector (MAIL_DRIVER) plus the
 * driver-specific credentials are read via IntegrationConfig::config('email').
 * On local dev this defaults to smtp4dev (localhost:25, no auth); inspect
 * caught mail at http://localhost:5000.
 *
 * Supported drivers:
 *   - smtp (default) — PHPMailer over SMTP. Use against smtp4dev locally
 *                      or your real provider in prod.
 *   - log            — Append the full message (recipient, subject, HTML,
 *                      text) to storage/logs/mail.log instead of sending.
 *                      Useful when you don't want to install smtp4dev. The
 *                      file is auto-created on first send.
 *   - mail           — PHP's built-in mail() — production fallback only.
 *
 * Every send attempt is logged to message_log regardless of driver.
 */
class MailService implements MailDriver
{
    private Database $db;
    private array    $config;

    public function __construct()
    {
        $this->db     = Database::getInstance();
        $this->config = $this->loadConfig();
    }

    private function loadConfig(): array
    {
        $env = IntegrationConfig::config('email');

        $driver = $env['driver'] ?? 'smtp';

        // SMTP2GO's SMTP endpoints (mail.smtp2go.com on 2525/587/8025) all
        // require STARTTLS, and its integration descriptor exposes no
        // encryption env var — so default the smtp2go driver to STARTTLS
        // when nothing is configured. Without this the transport connects
        // in plaintext and SMTP2GO rejects the send ("transport returned
        // false (no exception)").
        $encryption = (string) ($env['encryption'] ?? '');
        if ($encryption === '' && $driver === 'smtp2go') {
            $encryption = 'tls';
        }

        return [
            'driver'            => $driver,
            'host'              => $env['host']             ?? 'localhost',
            'port'              => (int) ($env['port']      ?? 25),
            'encryption'        => $encryption,
            'username'          => $env['username']         ?? '',
            'password'          => $env['password']         ?? '',
            'from_address'      => $env['from_address']     ?? 'noreply@example.com',
            'from_name'         => $env['from_name']        ?? ($_ENV['APP_NAME'] ?? 'App'),
            // Empty unless MAIL_REPLY_TO is set, so existing installs are unchanged.
            'reply_to'          => $env['reply_to']         ?? '',
            'sendgrid_api_key'  => $env['api_key']          ?? '',
            'mailgun_api_key'   => $env['api_key']          ?? '',
            'mailgun_domain'    => $env['domain']           ?? '',
            'mailgun_endpoint'  => $env['endpoint']         ?? 'api.mailgun.net',
            'ses_region'        => $env['region']           ?? '',
            'ses_access_key'    => $env['access_key']       ?? '',
            'ses_secret_key'    => $env['secret_key']       ?? '',
            'allow_self_signed' => ($_ENV['APP_ENV'] ?? 'production') !== 'production',
        ];
    }

    private const RETRY_BACKOFF_MINUTES = [1, 5, 25];
    private const MAX_ATTEMPTS          = 3;

    /**
     * Send an email. Returns true on successful transport, false on
     * failure (which has already been logged + queued for retry).
     *
     * Pass an optional $chargeUserId to attribute the send to a user. On a
     * successful send we emit a `mail.sent` event carrying the recipient +
     * the attributed user id, so a host can meter/bill it from a listener.
     * The bare framework has no listener, so attribution is a no-op. Pass
     * null (default) for system-triggered mail (claim emails, password
     * resets, queue retries, 2FA codes) that shouldn't be attributed.
     */
    public function send(string $to, string $subject, string $htmlBody, string $textBody = '', ?int $chargeUserId = null): bool
    {
        $logId = $this->db->insert('message_log', [
            'channel'      => 'email',
            'recipient'    => $to,
            'subject'      => $subject,
            'body'         => $htmlBody,
            'status'       => 'queued',
            'provider'     => $this->config['driver'] ?? 'smtp',
            'max_attempts' => self::MAX_ATTEMPTS,
        ]);

        $ok = $this->attemptSend($logId, $to, $subject, $htmlBody, $textBody);
        // Delivery hook: announce a successful send so a host can meter/bill
        // it (when attributed to a user) or otherwise react. Fire-and-forget;
        // no listener on a bare framework install.
        if ($ok && class_exists(\Core\Events\EventBus::class)) {
            \Core\Events\EventBus::emit('mail.sent', [
                'to'             => $to,
                'subject'        => $subject,
                'charge_user_id' => $chargeUserId,
            ]);
        }
        return $ok;
    }

    public function resend(int $logId): bool
    {
        $row = $this->db->fetchOne(
            "SELECT * FROM message_log WHERE id = ? AND channel = 'email' LIMIT 1",
            [$logId]
        );
        if (!$row) return false;
        if ($row['status'] === 'sent') return true;

        return $this->attemptSend(
            (int)$row['id'],
            (string)$row['recipient'],
            (string)($row['subject'] ?? ''),
            (string)($row['body']    ?? ''),
            ''
        );
    }

    private function attemptSend(int $logId, string $to, string $subject, string $html, string $text): bool
    {
        try {
            $success = $this->doSend($to, $subject, $html, $text);
            if ($success) {
                $this->db->update('message_log',
                    [
                        'status'             => 'sent',
                        'sent_at'            => date('Y-m-d H:i:s'),
                        'last_attempted_at'  => date('Y-m-d H:i:s'),
                        'next_attempt_at'    => null,
                        'attempts'           => $this->currentAttempts($logId) + 1,
                        'error'              => null,
                    ],
                    'id = ?', [$logId]
                );
                return true;
            }
            $this->markFailed($logId, 'Transport returned false (no exception).');
            return false;
        } catch (\Throwable $e) {
            $this->markFailed($logId, $e->getMessage());
            return false;
        }
    }

    private function currentAttempts(int $logId): int
    {
        $row = $this->db->fetchOne("SELECT attempts FROM message_log WHERE id = ?", [$logId]);
        return (int)($row['attempts'] ?? 0);
    }

    private function markFailed(int $logId, string $errorMessage): void
    {
        $row = $this->db->fetchOne("SELECT attempts, max_attempts FROM message_log WHERE id = ?", [$logId]);
        $attempts = (int)($row['attempts'] ?? 0) + 1;
        $max      = (int)($row['max_attempts'] ?? self::MAX_ATTEMPTS);

        $delayMinutes = self::RETRY_BACKOFF_MINUTES[$attempts - 1] ?? null;
        $nextAt = ($attempts < $max && $delayMinutes !== null)
            ? date('Y-m-d H:i:s', time() + ($delayMinutes * 60))
            : null;

        $this->db->update('message_log',
            [
                'status'            => 'failed',
                'error'             => substr($errorMessage, 0, 65000),
                'attempts'          => $attempts,
                'last_attempted_at' => date('Y-m-d H:i:s'),
                'next_attempt_at'   => $nextAt,
            ],
            'id = ?', [$logId]
        );
    }

    private function doSend(string $to, string $subject, string $html, string $text): bool
    {
        $driver = strtolower($this->config['driver'] ?? 'smtp');

        // Phase 43.195b H2 — strip CRLF from every header-bound field at
        // the bottleneck. Pre-fix only Subject + from_name were sanitized
        // (Phase 43.187c S4), but $to (sourced from users.email — could
        // contain `\r\nBcc: attacker@evil` if a future signup flow lands
        // a non-normalized email) was NOT sanitized, and from_address
        // was missed too. The bare mail() path is the only driver
        // currently affected — PHPMailer's SMTP path escapes internally
        // — but defense-in-depth + future-proofing wins by sanitizing
        // here before any driver branch.
        //
        // `_address` fields strip newlines entirely (a legit email
        // never contains them). `_name` fields + Subject collapse
        // newlines to spaces (a name CAN legitimately wrap in rare
        // formats; full-strip would be too aggressive).
        $to      = preg_replace('/[\r\n]+/', '',  $to);
        $subject = preg_replace('/[\r\n]+/', ' ', $subject);

        // smtp2go is an SMTP provider (mail.smtp2go.com on 2525/587/8025),
        // so route it through the SMTP sender like the generic 'smtp'
        // driver — its host/port/credentials/encryption are already in
        // $this->config. Without this it fell through to the bare
        // mail()/sendmail path below, which isn't installed on most
        // servers ("sendmail: not found").
        if ($driver === 'smtp' || $driver === 'smtp2go') {
            return $this->sendSmtp($to, $subject, $html, $text);
        }
        if ($driver === 'log') {
            return $this->sendToLog($to, $subject, $html, $text);
        }

        $fromName    = preg_replace('/[\r\n]+/', ' ', (string) $this->config['from_name']);
        $fromAddress = preg_replace('/[\r\n]+/', '',  (string) $this->config['from_address']);
        $headers  = "MIME-Version: 1.0\r\nContent-type: text/html; charset=utf-8\r\n";
        $headers .= "From: $fromName <$fromAddress>\r\n";
        $replyTo  = preg_replace('/[\r\n]+/', '', trim((string) ($this->config['reply_to'] ?? '')));
        if ($replyTo !== '') {
            $headers .= "Reply-To: $replyTo\r\n";
        }
        return mail($to, $subject, $html, $headers);
    }

    private function sendToLog(string $to, string $subject, string $html, string $text): bool
    {
        $dir = BASE_PATH . '/storage/logs';
        if (!is_dir($dir) && !mkdir($dir, 0750, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create mail log directory: $dir");
        }

        $path = $dir . '/mail.log';
        $now  = date('Y-m-d H:i:s');
        $from = sprintf('%s <%s>', $this->config['from_name'], $this->config['from_address']);

        $entry = "================================================================\n"
               . "[$now] MAIL_DRIVER=log\n"
               . "From:    $from\n"
               . "To:      $to\n"
               . "Subject: $subject\n"
               . "----------------------------------------------------------------\n"
               . ($text !== '' ? "TEXT:\n$text\n----\n" : '')
               . "HTML:\n$html\n"
               . "================================================================\n\n";

        if (file_put_contents($path, $entry, FILE_APPEND | LOCK_EX) === false) {
            throw new \RuntimeException("Cannot write to mail log: $path");
        }
        return true;
    }

    private function sendSmtp(string $to, string $subject, string $html, string $text): bool
    {
        if (!class_exists(PHPMailer::class)) {
            throw new \RuntimeException(
                'PHPMailer is not installed. Run: composer require phpmailer/phpmailer'
            );
        }

        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host    = $this->config['host'];
        $mail->Port    = (int)$this->config['port'];
        $mail->CharSet = 'UTF-8';

        if (!empty($this->config['username'])) {
            $mail->SMTPAuth = true;
            $mail->Username = $this->config['username'];
            $mail->Password = $this->config['password'] ?? '';
        } else {
            $mail->SMTPAuth = false;
        }

        $encryption = strtolower((string)($this->config['encryption'] ?? ''));
        if ($encryption === 'tls') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        } elseif ($encryption === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } else {
            $mail->SMTPSecure  = false;
            $mail->SMTPAutoTLS = false;
        }

        if (!empty($this->config['allow_self_signed'])) {
            $mail->SMTPOptions = [
                'ssl' => [
                    'verify_peer'       => false,
                    'verify_peer_name'  => false,
                    'allow_self_signed' => true,
                ],
            ];
        }

        $mail->setFrom($this->config['from_address'], $this->config['from_name']);

        // Replies belong to a human. From: stays as configured so the sending
        // identity is unchanged; only the reply target moves.
        $replyTo = trim((string) ($this->config['reply_to'] ?? ''));
        if ($replyTo !== '') {
            $mail->addReplyTo($replyTo);
        }
        $mail->addAddress($to);
        $mail->Subject = $subject;
        $mail->isHTML(true);
        $mail->Body    = $html;
        $mail->AltBody = $text !== '' ? $text : self::plainText($html);

        return $mail->send();
    }

    /**
     * The plain-text part of an HTML email, when the caller gave none.
     *
     * ⚠ IT WAS strip_tags($html), WHICH KEEPS THE TEXT OF A <style> BLOCK. Every template with a stylesheet in
     * its <head> sent a plain-text part that opened with a paragraph of raw CSS — what a text-only mail client,
     * a notification preview and a spam filter all read first (StoriesDen first-use walk-through, 30 Nov 2026).
     * The head, styles and scripts go; block ends become line breaks; a link keeps its address, because in
     * plain text the address IS the link.
     */
    public static function plainText(string $html): string
    {
        $t = preg_replace('#<(head|style|script|title)\b[^>]*>.*?</\1\s*>#is', '', $html) ?? $html;
        $t = preg_replace_callback('#<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)</a\s*>#is', static function (array $m): string {
            $href = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $label = trim(html_entity_decode(strip_tags($m[3]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($label === '' || $label === $href) return $href;
            return str_starts_with($href, 'mailto:') || str_starts_with($href, '#') ? $label : $label . ': ' . $href;
        }, $t) ?? $t;
        $t = preg_replace('#<br\s*/?>#i', "\n", $t) ?? $t;
        $t = preg_replace('#</(p|div|h[1-6]|li|tr|table|blockquote|section)\s*>#i', "\n\n", $t) ?? $t;
        $t = html_entity_decode(strip_tags($t), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $lines = array_map(static fn (string $l): string => trim(preg_replace('/[ \t]+/', ' ', $l) ?? $l), explode("\n", str_replace("\r", '', $t)));
        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '');
    }

    public function sendTemplate(string $to, string $subject, string $template, array $vars = [], ?int $chargeUserId = null): bool
    {
        // Phase 43.201a C3 — template-name allowlist to close the LFI
        // surface. Every internal caller passes a hardcoded slug today,
        // but the signature is public — a future caller forwarding user
        // input (a webhook handler picking a template by user setting,
        // a notification preference page that exposes template choice)
        // would let an attacker pass `template = "../../config/database"`
        // which would resolve `BASE_PATH . "/app/Views/emails/../../config/database.php"`
        // → arbitrary PHP file inclusion with extract($vars) feeding
        // variables into the included file's scope.
        if (!preg_match('/^[a-z0-9_-]+$/i', $template)) {
            throw new \InvalidArgumentException("MailService::sendTemplate: invalid template name '$template' — must match /^[a-z0-9_-]+$/i.");
        }
        ob_start();
        extract($vars, EXTR_SKIP);
        $templatePath = BASE_PATH . "/app/Views/emails/$template.php";
        if (file_exists($templatePath)) {
            include $templatePath;
        }
        $html = ob_get_clean();
        return $this->send($to, $subject, $html, '', $chargeUserId);
    }
}
