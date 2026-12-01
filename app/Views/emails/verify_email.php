<?php
/*
 * Email-address confirmation.
 *
 * ⚠ INLINE STYLES ONLY. This was a stylesheet in the head, built on CSS custom properties (the theme's colour variables), which no
 * mail client resolves, so the header and button lost their colour, and the block itself came out as the first
 * paragraph of the plain-text part (StoriesDen first-use walk-through, 30 Nov 2026). The button takes the site's
 * own primary colour when it is a plain hex value, and a neutral dark grey otherwise.
 *
 * ⚠ IT SAYS WHAT CONFIRMING IS FOR. "Activate all features" named nothing. On a site that requires a confirmed
 * address to sign in (require_email_verify), that is the one thing a new member must know: they are signed in now,
 * and cannot sign in again until they confirm.
 */
$__site   = (string) setting('site_name', 'App');
$__accent = (string) setting('theme.palette.primary.bg', '');
if (!preg_match('/^#[0-9a-f]{6}$/i', $__accent)) { $__accent = '#374151'; }
$__req = setting('require_email_verify', false);
$__req = $__req === true || in_array(strtolower((string) $__req), ['1', 'true', 'yes', 'on'], true);
?><!DOCTYPE html><html><head><meta charset="UTF-8"><title>Confirm your email address</title></head>
<body style="margin:0;padding:24px 12px;background:#f4f4f5;font-family:'Helvetica Neue',Arial,sans-serif;color:#1f2937;">
<div style="max-width:520px;margin:0 auto;background:#ffffff;border-radius:10px;border:1px solid #e5e7eb;">
  <div style="padding:28px 28px 8px;">
    <h1 style="margin:0 0 16px;font-size:20px;line-height:1.3;color:#111827;">Confirm your email address</h1>
    <p style="margin:0 0 14px;font-size:15px;line-height:1.6;">Hi <?= e($user['first_name'] ?? 'there') ?>,</p>
    <p style="margin:0 0 14px;font-size:15px;line-height:1.6;">Thanks for joining <?= e($__site) ?>. Please confirm that this is your email address.</p>
    <?php if ($__req): ?>
    <p style="margin:0 0 14px;font-size:15px;line-height:1.6;"><strong>You'll need to confirm it before you can sign in again.</strong> You're signed in now, so you can keep going and confirm whenever suits you.</p>
    <?php else: ?>
    <p style="margin:0 0 14px;font-size:15px;line-height:1.6;">It lets us know that account emails, such as password resets, reach you.</p>
    <?php endif; ?>
    <p style="margin:22px 0;text-align:center;">
      <a href="<?= e($verifyUrl) ?>" style="display:inline-block;background:<?= e($__accent) ?>;color:#ffffff;padding:12px 28px;border-radius:6px;text-decoration:none;font-weight:600;font-size:15px;">Confirm my email address</a>
    </p>
    <p style="margin:0 0 14px;font-size:13px;line-height:1.6;color:#4b5563;">If the button doesn't work, paste this link into your browser:<br>
      <span style="word-break:break-all;color:#374151;"><?= e($verifyUrl) ?></span></p>
    <p style="margin:0 0 20px;font-size:13px;line-height:1.6;color:#4b5563;">If you didn't create an account, you can ignore this email.</p>
  </div>
  <div style="padding:14px 28px;border-top:1px solid #e5e7eb;font-size:12px;color:#6b7280;text-align:center;"><?= e($__site) ?></div>
</div>
</body></html>
