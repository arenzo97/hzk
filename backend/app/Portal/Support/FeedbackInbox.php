<?php

declare(strict_types=1);

namespace App\Portal\Support;

use App\Enums\FeedbackStatus;
use App\Models\PortalFeedback;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/** Feedback sent from the portal's Support page, and the admin inbox's resolve / reopen. */
class FeedbackInbox
{
    public const MAX_PER_HOUR = 5;

    public const WINDOW_SECONDS = 3600;

    public function submit(User $user, string $subject, string $message): PortalFeedback
    {
        $key = 'portal-feedback:'.$user->getKey();

        if (RateLimiter::tooManyAttempts($key, self::MAX_PER_HOUR)) {
            throw new TooManyRequestsHttpException(RateLimiter::availableIn($key), 'You have sent a lot of feedback recently. Please try again later.');
        }

        RateLimiter::hit($key, self::WINDOW_SECONDS);

        return PortalFeedback::create([
            'user_id' => $user->getKey(),
            'subject' => $subject,
            'message' => $message,
            'status' => FeedbackStatus::New,
        ]);
    }

    public function resolve(PortalFeedback $feedback, User $by): void
    {
        $feedback->update([
            'status' => FeedbackStatus::Resolved,
            'resolved_at' => now(),
            'resolved_by' => $by->getKey(),
        ]);
    }

    public function reopen(PortalFeedback $feedback): void
    {
        $feedback->update([
            'status' => FeedbackStatus::New,
            'resolved_at' => null,
            'resolved_by' => null,
        ]);
    }
}
