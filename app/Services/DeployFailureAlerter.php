<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Enums\UserRole;
use App\Jobs\Notifications\SendClaudeRoutineAlert;
use App\Models\DeployEvent;
use App\Models\NotificationChannel;
use App\Models\User;
use App\Notifications\DeployFailedSmokeTestsNotification;
use App\Support\SecretRedactor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Single point that emails admins when a deployment is judged failed. This alert is the
 * only failure signal (no automatic rollback), so every failing path goes through here
 * and a given DeployEvent never alerts twice.
 */
class DeployFailureAlerter
{
    private const LOCK_TTL_HOURS = 24;

    public function alert(DeployEvent $deployEvent): void
    {
        if (! Cache::add("deploy-failed-alert:{$deployEvent->id}", true, now()->addHours(self::LOCK_TTL_HOURS))) {
            return;
        }

        // Admins of the deployment's team only; an event without a team keeps alerting every admin.
        $teamId = $deployEvent->team_id;
        $admins = User::admin()->when($teamId !== null, fn ($q) => $q->where('team_id', $teamId))->get();

        if ($admins->isEmpty()) {
            Log::warning('DeployFailureAlerter: no admin to alert', ['deploy_event_id' => $deployEvent->id]);
        } else {
            $notification = new DeployFailedSmokeTestsNotification($deployEvent);

            foreach ($admins as $admin) {
                try {
                    $admin->notify($notification);
                } catch (Throwable $e) {
                    Log::error('DeployFailureAlerter: failed to notify admin', [
                        'deploy_event_id' => $deployEvent->id,
                        'user_id' => $admin->id,
                        'error' => SecretRedactor::redact($e->getMessage()),
                    ]);
                }
            }
        }

        $this->alertClaudeChannels($deployEvent, $admins);
    }

    /**
     * The application, URLs and smoke test results a deployment carries must not leave the
     * instance operator. The mail goes to every admin alerted (see alert()), but a Claude session
     * is launched only for the active Claude channels of the teams of the super-admins among them
     * (the instance operators). A plain admin's team gets the mail only. A failure here must never
     * undo the mails already sent.
     *
     * @param  Collection<int, User>  $admins
     */
    private function alertClaudeChannels(DeployEvent $deployEvent, Collection $admins): void
    {
        try {
            $teamIds = $admins
                ->filter(fn (User $admin) => $admin->role === UserRole::SUPER_ADMIN)
                ->pluck('team_id')
                ->filter()
                ->unique()
                ->values();

            if ($teamIds->isEmpty()) {
                Log::warning('DeployFailureAlerter: no super-admin team, Claude channels not alerted', [
                    'deploy_event_id' => $deployEvent->id,
                ]);

                return;
            }

            $channels = NotificationChannel::withoutGlobalScopes()
                ->where('type', ChannelType::CLAUDE->value)
                ->where('is_active', true)
                ->whereIn('team_id', $teamIds)
                ->get();

            foreach ($channels as $channel) {
                SendClaudeRoutineAlert::dispatch($channel, 'deploy', $deployEvent->id);
            }
        } catch (Throwable $e) {
            Log::error('DeployFailureAlerter: failed to dispatch the Claude routine alert', [
                'deploy_event_id' => $deployEvent->id,
                'error' => SecretRedactor::redact($e->getMessage()),
            ]);
        }
    }
}
