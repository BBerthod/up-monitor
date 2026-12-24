<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** Way back in when both the phone and the recovery codes are lost. */
class DisableTwoFactorCommand extends Command
{
    protected $signature = 'users:disable-two-factor
                            {email : Email address of the account}';

    protected $description = 'Remove the second factor of an account whose owner lost their phone and recovery codes.';

    public function handle(TwoFactorService $twoFactor): int
    {
        $user = User::where('email', $this->argument('email'))->first();

        if ($user === null) {
            $this->error('No account uses this email address.');

            return self::FAILURE;
        }

        if (! $twoFactor->disable($user)) {
            $this->info('This account has no second factor: nothing to remove.');

            return self::SUCCESS;
        }

        Log::warning('Second factor removed from the command line', ['user_id' => $user->id]);
        $this->info('Second factor removed. The password alone now signs this account in; set up a new second factor from the profile.');

        return self::SUCCESS;
    }
}
