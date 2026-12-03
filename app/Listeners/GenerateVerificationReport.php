<?php

namespace App\Listeners;

use App\Events\VerificationCompleted;
use App\Services\AuditLogger;
use App\Services\Reports\ReportService;
use Throwable;

class GenerateVerificationReport
{
    public function handle(VerificationCompleted $event): void
    {
        try {
            app(ReportService::class)->generate($event->requestId);
        } catch (Throwable $e) {
            report($e);
            AuditLogger::log('report.failed', 'verification_request', $event->requestId);
        }
    }
}
