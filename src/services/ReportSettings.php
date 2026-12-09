<?php

declare(strict_types=1);

namespace App\Service;

use App\Mail\SmtpClient;
use App\Mail\WeeklyReport;
use App\Repository\ReportSettingsStore;
use Closure;
use RuntimeException;

/**
 * Saving the weekly report address of a server. A new or changed address gets no reports until someone opens
 * the single-use link sent to it, so the panel cannot send reports to someone else's inbox; only the link's
 * SHA-256 hash is stored. The same confirmed address keeps working and only its language changes.
 */
final class ReportSettings
{
    // how long a server waits before the next confirmation email, so the form cannot flood an inbox
    public const VERIFY_COOLDOWN_SECONDS = 300;

    // what save() did
    public const INVALID_EMAIL = 'invalid_email';
    public const DISABLED = 'disabled';
    public const LANGUAGE_SAVED = 'language_saved';
    public const PENDING_WITHOUT_SMTP = 'pending_without_smtp';
    public const VERIFICATION_SENT = 'verification_sent';
    public const RATE_LIMITED = 'rate_limited';
    public const FAILED = 'failed';

    /**
     * @param (Closure(string, string, string, string): void)|null $sendMail sends one email (to, subject, text, html)
     *        and throws RuntimeException when it could not; null when SMTP is not configured
     * @param string $appUrl the site's address, for the confirmation link
     */
    public function __construct(
        private ReportSettingsStore $store,
        private ?Closure $sendMail,
        private string $appUrl,
    ) {
    }

    /** Sends through the SMTP server from .env, if there is one, with links to APP_URL. */
    public static function fromEnvironment(ReportSettingsStore $store): self
    {
        $sendMail = SmtpClient::isConfigured()
            ? static function (string $to, string $subject, string $text, string $html): void {
                SmtpClient::fromEnvironment()->send($to, $subject, $text, $html);
            }
            : null;

        return new self($store, $sendMail, trim((string) getenv('APP_URL')));
    }

    /**
     * Saves the report address and language of a server; a null address turns the reports off.
     *
     * @return self::INVALID_EMAIL|self::DISABLED|self::LANGUAGE_SAVED|self::PENDING_WITHOUT_SMTP|self::VERIFICATION_SENT|self::RATE_LIMITED|self::FAILED
     * @throws RuntimeException when the database or the email fails; after a failed email the previous address is back
     */
    public function save(string $platform, string $serverId, ?string $email, string $language): string
    {
        if ($email === null) {
            return $this->store->clearReportSettings($platform, $serverId, $language) ? self::DISABLED : self::FAILED;
        }

        if (!SmtpClient::isValidEmail($email)) {
            return self::INVALID_EMAIL;
        }

        $existing = $this->store->findReportSettings($platform, $serverId);

        if ($existing === null) {
            return self::FAILED;
        }

        // the same address, already confirmed: only the language changes
        if ($existing['email'] !== null && strcasecmp($existing['email'], $email) === 0 && $existing['verifiedAt'] !== null) {
            return $this->store->updateReportLanguage($platform, $serverId, $language) ? self::LANGUAGE_SAVED : self::FAILED;
        }

        // without SMTP no link can be sent: the address waits unconfirmed and gets no reports
        if ($this->sendMail === null) {
            $claim = $this->store->claimPendingReportEmail($platform, $serverId, $email, $language, null, self::VERIFY_COOLDOWN_SECONDS);

            return $claim['status'] === 'claimed' ? self::PENDING_WITHOUT_SMTP : self::FAILED;
        }

        if (!WeeklyReport::isValidAppUrl($this->appUrl)) {
            error_log('Panel could not send weekly report verification: APP_URL is missing or invalid');

            return self::FAILED;
        }

        $token = bin2hex(random_bytes(32));
        $mail = WeeklyReport::renderVerification($language, $this->appUrl, $token);

        // the cooldown is claimed before the email goes out, so no row stays locked while SMTP talks
        $claim = $this->store->claimPendingReportEmail(
            $platform,
            $serverId,
            $email,
            $language,
            hash('sha256', $token),
            self::VERIFY_COOLDOWN_SECONDS,
        );

        if ($claim['status'] === 'rate_limited') {
            return self::RATE_LIMITED;
        }

        if ($claim['status'] !== 'claimed' || $claim['previous'] === null) {
            return self::FAILED;
        }

        try {
            ($this->sendMail)($email, $mail['subject'], $mail['text'], $mail['html']);
        } catch (RuntimeException $error) {
            // the previous address comes back; the time of this attempt stays, so trying again still waits
            $previous = $claim['previous'];
            $this->store->restoreReportEmailAfterFailure(
                $platform,
                $serverId,
                $previous['email'],
                $previous['language'],
                $previous['verifiedAt'],
            );

            throw $error;
        }

        return self::VERIFICATION_SENT;
    }
}
