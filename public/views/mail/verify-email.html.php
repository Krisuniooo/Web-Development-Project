<?php
/**
 * The HTML of the email that confirms a new weekly report address, from App\Mail\WeeklyReport::renderVerification().
 * Every style is inline, since many email clients drop <style>.
 *
 * @var callable(mixed): string $e any value, safe in HTML
 * @var callable(string): string $t a text in the email's language, safe in HTML
 * @var string $language
 * @var string $subject
 * @var string $appName
 * @var string $body
 * @var string $verifyUrl
 */
?>
<!DOCTYPE html>
<html lang="<?= $e($language) ?>">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title><?= $e($subject) ?></title>
</head>
<body style="margin:0;padding:24px 12px;background-color:#0D0F1C;color:#E7E9F5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:520px;margin:0 auto;background-color:#151930;border:1px solid #2A3056;border-radius:14px;overflow:hidden;">
    <tr>
      <td style="padding:24px;">
        <div style="font-size:12px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#8F9CFF;"><?= $e($appName) ?></div>
        <h1 style="margin:8px 0 12px;font-size:20px;line-height:1.3;color:#E7E9F5;"><?= $t('report.verify_email.heading') ?></h1>
        <p style="margin:0 0 20px;font-size:14px;line-height:1.6;color:#C3C7DE;"><?= $e($body) ?></p>
        <div style="text-align:center;margin:20px 0;">
          <a href="<?= $e($verifyUrl) ?>" style="display:inline-block;padding:10px 22px;background-color:#8F9CFF;color:#0D0F1C;font-weight:700;font-size:14px;text-decoration:none;border-radius:999px;"><?= $t('report.verify_email.cta') ?></a>
        </div>
        <p style="margin:20px 0 0;font-size:12px;line-height:1.5;color:#9097B8;"><?= $t('report.verify_email.ignore') ?></p>
      </td>
    </tr>
  </table>
</body>
</html>
