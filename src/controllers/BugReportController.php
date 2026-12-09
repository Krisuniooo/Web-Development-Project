<?php

declare(strict_types=1);

namespace App\Controller;

use App\Log;
use App\Repository\BugReportRepository;
use App\Service\ImageUpload;
use RuntimeException;

/**
 * Handles saving bug reports with optional screenshot uploads submitted from the in-page modal.
 * Enforces a per-server daily submission cap in PostgreSQL before accepting any uploaded bytes.
 */
final class BugReportController extends AbstractPanelController
{
    private const FALLBACK_URL = '/app';
    private const MIN_TITLE = 3;
    private const MAX_TITLE = 120;
    private const MIN_DESCRIPTION = 10;
    private const MAX_DESCRIPTION = 2000;
    private const MAX_PER_SERVER_PER_DAY = 5;

    /** Keeps direct links to /app/bugs working by opening the modal on Overview. */
    public function index(): void
    {
        $this->requireManagedServer();
        $this->redirect('/app?bugs=1');
    }

    public function create(): void
    {
        [$user, $managedServer] = $this->requireForm();
        $returnTo = $this->returnPath();

        $title = trim((string) ($_POST['title'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $titleLength = mb_strlen($title);
        $descriptionLength = mb_strlen($description);

        if ($titleLength < self::MIN_TITLE || $titleLength > self::MAX_TITLE) {
            $this->notice('bugs.error.title', isError: true);
            $this->redirect($returnTo);
        }

        if ($descriptionLength < self::MIN_DESCRIPTION || $descriptionLength > self::MAX_DESCRIPTION) {
            $this->notice('bugs.error.description', isError: true);
            $this->redirect($returnTo);
        }

        $uploader = new ImageUpload();
        $screenshotPath = null;

        try {
            $repository = new BugReportRepository($this->database());

            // Check per-server daily quota BEFORE decoding or storing any uploaded screenshot
            if ($repository->countRecentForServer($user['platform'], $managedServer['id'], 24) >= self::MAX_PER_SERVER_PER_DAY) {
                $this->notice('bugs.error.rate_limit', isError: true);
                $this->redirect($returnTo);
            }

            $upload = $uploader->storeUploaded(is_array($_FILES['screenshot'] ?? null) ? $_FILES['screenshot'] : []);

            if ($upload['error'] !== null) {
                $this->notice($upload['error'], isError: true);
                $this->redirect($returnTo);
            }

            $screenshotPath = $upload['path'];

            $created = $repository->createWithinDailyLimit(
                $user['platform'],
                $managedServer['id'],
                $user['id'],
                $user['name'],
                $title,
                $description,
                $screenshotPath,
                self::MAX_PER_SERVER_PER_DAY,
                24,
            );

            if ($created === null) {
                $uploader->delete($screenshotPath);
                $this->notice('bugs.error.rate_limit', isError: true);
                $this->redirect($returnTo);
            }

            $this->notice('bugs.created');
        } catch (RuntimeException $exception) {
            // never leave an orphaned file behind if inserting the database row failed
            $uploader->delete($screenshotPath);
            Log::error('Panel could not save bug report', $exception);
            $this->notice('bugs.error.save', isError: true);
        }

        $this->redirect($returnTo);
    }

    /** Internal panel path to return to after POST; rejects external URLs and unexpected schemes. */
    private function returnPath(): string
    {
        $candidate = trim((string) ($_POST['return'] ?? ''));

        if ($candidate !== '' && str_starts_with($candidate, '/app') && !str_starts_with($candidate, '//') && !str_contains($candidate, "\r") && !str_contains($candidate, "\n")) {
            return $candidate;
        }

        return self::FALLBACK_URL;
    }
}
