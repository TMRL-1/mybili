<?php
namespace App\Jobs;

use App\Models\Subscription;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Log;

class UpdateSubscriptionJob extends BaseScheduledRateLimitedJob
{
    public $tries = 1;

    protected $subscription;
    protected $pullAll;

    public function __construct(Subscription $subscription, bool $pullAll = false)
    {
        $this->subscription = $subscription;
        $this->pullAll      = $pullAll;
    }

    protected function getRateLimitKey(): string
    {
        return 'update_job';
    }

    protected function process(): void
    {
        app(SubscriptionService::class)->updateSubscription($this->subscription, $this->pullAll);
    }

    /**
     * Defer ourselves by re-dispatching a fresh copy with a delay, rather than
     * using the base class's release($availableIn). The base default burns an
     * attempt on every rate-limited pick-up, and when the Laravel RateLimiter
     * reports available_in=0 (a known race at the very tail of a decay window
     * when TTL has expired but the counter key not yet cleared), release(0)
     * re-queues immediately; the worker picks the job back up within
     * milliseconds, hits rate limit again, release(0) again - exhausts tries=3
     * in ~4 seconds and Horizon fires MaxAttemptsExceededException without
     * process() ever being called. Diagnostic confirmed this exact pattern:
     * no "Job processing failed:" line in laravel.log because process() never
     * ran; just 4 release cycles in 4 seconds.
     *
     * Re-dispatch clears the duplicate-check key so the new dispatch is allowed
     * through, and uses a delay of max(availableIn, decaySeconds) + 2 so the
     * claimed update_job window (6s / 6 jobs) has definitely rolled over before
     * the new job hits the scheduler. No attempts burned because the original
     * job exits cleanly; the deferred copy starts fresh.
     */
    protected function onRateLimited(int $availableIn): void
    {
        $decay = $this->getDecaySeconds();
        $delay = max($availableIn, $decay) + 2;

        $this->clearDuplicateCheck();

        $args = [$this->subscription, $this->pullAll];
        $job  = new static($this->subscription, $this->pullAll);
        $job->setJobArgs($args);
        Redis::setex($job->duplicateCheckKey, self::DUPLICATE_CHECK_TTL, (string) time());
        dispatch($job)
            ->onQueue('bilibili-rate-limit')
            ->delay(now()->addSeconds($delay));

        Log::info('UpdateSubscriptionJob deferred on rate limit', [
            'subscription_id' => $this->subscription->id,
            'available_in'    => $availableIn,
            'delay'           => $delay,
        ]);
    }

    public function displayName(): string
    {
        return 'Update Subscription Job';
    }
}
