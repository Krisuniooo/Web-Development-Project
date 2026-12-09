<?php
/**
 * The HTML of the weekly report email, from App\Mail\WeeklyReport::render(). Every style is inline and the layout is
 * made of tables, since many email clients drop <style> and do not know flexbox or grid.
 *
 * @var callable(mixed): string $e any value, safe in HTML
 * @var callable(string): string $t a text in the email's language, safe in HTML
 * @var string $language
 * @var string $subject
 * @var string $appName
 * @var string $heading
 * @var string $period
 * @var string $panelUrl
 * @var array{checked: int, acted: int, failed: int} $totals
 * @var list<array{name: string, count: int}> $categories each rule and how often it was broken
 * @var list<array{name: string, status: string, counts: string}> $channels
 */
$cell = 'padding:8px 0;border-bottom:1px solid #2A3056;';
$tile = 'background-color:#1C2140;border:1px solid #2A3056;border-radius:10px;padding:12px;text-align:center;';
$tileLabel = 'margin-top:4px;font-size:12px;color:#9097B8;';
?>
<!DOCTYPE html>
<html lang="<?= $e($language) ?>">
<head>
<meta charset="UTF-8" />
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<title><?= $e($subject) ?></title>
</head>
<body style="margin:0;padding:24px 12px;background-color:#0D0F1C;color:#E7E9F5;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background-color:#151930;border:1px solid #2A3056;border-radius:14px;overflow:hidden;">
    <tr>
      <td style="padding:24px 24px 16px;border-bottom:1px solid #2A3056;">
        <div style="font-size:12px;font-weight:700;letter-spacing:0.08em;text-transform:uppercase;color:#8F9CFF;"><?= $e($appName) ?></div>
        <h1 style="margin:6px 0 4px;font-size:22px;line-height:1.25;color:#E7E9F5;"><?= $e($heading) ?></h1>
        <p style="margin:0;font-size:13px;color:#9097B8;"><?= $e($period) ?></p>
      </td>
    </tr>
    <tr>
      <td style="padding:20px 24px;">
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:separate;border-spacing:8px 0;margin:0 -8px;">
          <tr>
            <td width="33%" style="<?= $tile ?>">
              <div style="font-size:22px;font-weight:800;color:#E7E9F5;"><?= $e($totals['checked']) ?></div>
              <div style="<?= $tileLabel ?>"><?= $t('overview.checked') ?></div>
            </td>
            <td width="33%" style="<?= $tile ?>">
              <div style="font-size:22px;font-weight:800;color:#8F9CFF;"><?= $e($totals['acted']) ?></div>
              <div style="<?= $tileLabel ?>"><?= $t('overview.acted') ?></div>
            </td>
            <td width="33%" style="<?= $tile ?>">
              <div style="font-size:22px;font-weight:800;color:<?= $totals['failed'] > 0 ? '#FF5D78' : '#E7E9F5' ?>;"><?= $e($totals['failed']) ?></div>
              <div style="<?= $tileLabel ?>"><?= $t('overview.failed') ?></div>
            </td>
          </tr>
        </table>

        <h2 style="margin:24px 0 8px;font-size:15px;color:#E7E9F5;"><?= $t('overview.rules') ?></h2>
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;">
          <?php foreach ($categories as $category): ?>
            <tr><td style="<?= $cell ?>color:#C3C7DE;"><?= $e($category['name']) ?></td><td style="<?= $cell ?>text-align:right;font-weight:700;color:#E7E9F5;"><?= $e($category['count']) ?></td></tr>
          <?php endforeach; ?>
        </table>

        <h2 style="margin:24px 0 0;font-size:15px;color:#E7E9F5;"><?= $t('overview.channels') ?></h2>
        <?php if ($channels === []): ?>
          <p style="margin:8px 0 0;color:#9097B8;font-size:14px;"><?= $t('report.email.no_channels') ?></p>
        <?php else: ?>
          <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;margin-top:8px;">
            <?php foreach ($channels as $channel): ?>
              <tr><td style="<?= $cell ?>color:#E7E9F5;font-weight:600;"><?= $e($channel['name']) ?> <span style="color:#9097B8;font-weight:400;font-size:12px;">(<?= $e($channel['status']) ?>)</span></td><td style="<?= $cell ?>text-align:right;color:#C3C7DE;font-size:13px;"><?= $e($channel['counts']) ?></td></tr>
            <?php endforeach; ?>
          </table>
        <?php endif; ?>

        <div style="margin-top:24px;text-align:center;">
          <a href="<?= $e($panelUrl) ?>" style="display:inline-block;padding:10px 22px;background-color:#8F9CFF;color:#0D0F1C;font-weight:700;font-size:14px;text-decoration:none;border-radius:999px;"><?= $t('report.email.open_panel') ?></a>
        </div>
      </td>
    </tr>
    <tr>
      <td style="padding:16px 24px;border-top:1px solid #2A3056;font-size:12px;color:#9097B8;line-height:1.5;">
        <?= $t('report.email.footer') ?>
      </td>
    </tr>
  </table>
</body>
</html>
