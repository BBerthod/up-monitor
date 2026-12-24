<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\TwoFactorAuthentication;
use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use PragmaRX\Google2FA\Google2FA;
use Random\Randomizer;
use SensitiveParameter;

/**
 * Second factor of an account: codes of an authenticator app, and single-use recovery codes.
 *
 * Every change runs under a lock on the user row, so that two simultaneous requests can
 * neither spend the same code nor overwrite a second factor that has just been enabled.
 */
class TwoFactorService
{
    private const RECOVERY_CODE_COUNT = 8;

    /** 16 characters out of 31 (no 0, 1, i, l, o): about 79 bits, out of reach of guessing. */
    private const RECOVERY_CODE_LENGTH = 16;

    private const RECOVERY_CODE_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    /** 30-second steps accepted before and after the current one. */
    private const DRIFT_STEPS = 1;

    private const QR_CODE_SIZE = 240;

    public function __construct(private readonly Google2FA $google2fa) {}

    /** Draws a new secret, inactive until confirm(). False when the account is already protected. */
    public function prepare(User $user): bool
    {
        return $this->locked($user, function (?TwoFactorAuthentication $twoFactor) use ($user): bool {
            if ($twoFactor?->isConfirmed()) {
                return false;
            }

            $user->twoFactor()->updateOrCreate([], [
                'secret' => $this->google2fa->generateSecretKey(),
                'last_used_step' => null,
            ]);

            return true;
        });
    }

    /** @return array{secret: string, qrCode: string} What the authenticator app needs; the QR code is an SVG document. */
    public function enrolment(User $user): array
    {
        $secret = $user->twoFactor->secret;
        $writer = new Writer(new ImageRenderer(new RendererStyle(self::QR_CODE_SIZE), new SvgImageBackEnd));

        return [
            'secret' => $secret,
            'qrCode' => $writer->writeString($this->google2fa->getQRCodeUrl(config('app.name'), $user->email, $secret)),
        ];
    }

    /**
     * Enables the second factor once the app has proven it produces the right codes.
     *
     * @return list<string>|null The recovery codes, readable here only; null when the code is refused.
     */
    public function confirm(User $user, #[SensitiveParameter] string $code, string $ip): ?array
    {
        $this->throttle($user, $ip);

        return $this->locked($user, function (?TwoFactorAuthentication $twoFactor) use ($code): ?array {
            if ($twoFactor === null || $twoFactor->isConfirmed() || ! $this->spendAppCode($twoFactor, $this->normalize($code))) {
                return null;
            }

            $twoFactor->update(['confirmed_at' => now()]);

            return $this->replaceRecoveryCodes($twoFactor);
        });
    }

    /** Checks a code of the app or a recovery code, and spends it: the same one never passes twice. */
    public function verify(User $user, #[SensitiveParameter] string $code, string $ip): bool
    {
        $this->throttle($user, $ip);

        return $this->locked($user, function (?TwoFactorAuthentication $twoFactor) use ($code): bool {
            if (! $twoFactor?->isConfirmed()) {
                return false;
            }

            $code = $this->normalize($code);

            return $this->looksLikeAppCode($code)
                ? $this->spendAppCode($twoFactor, $code)
                : $this->spendRecoveryCode($twoFactor, $code);
        });
    }

    /** @return list<string>|null The new codes, readable here only; null when the account is not protected. */
    public function regenerateRecoveryCodes(User $user): ?array
    {
        return $this->locked($user, fn (?TwoFactorAuthentication $twoFactor): ?array => $twoFactor?->isConfirmed()
            ? $this->replaceRecoveryCodes($twoFactor)
            : null);
    }

    /** Never decrypts the secret, so it also works after APP_KEY was lost. True when the account was protected. */
    public function disable(User $user): bool
    {
        return $this->locked($user, function (?TwoFactorAuthentication $twoFactor): bool {
            $wasProtected = $twoFactor?->isConfirmed() ?? false;
            $twoFactor?->delete();

            return $wasProtected;
        });
    }

    /**
     * @template T
     *
     * @param  Closure(?TwoFactorAuthentication): T  $callback
     * @return T
     */
    private function locked(User $user, Closure $callback): mixed
    {
        $result = DB::transaction(function () use ($user, $callback): mixed {
            User::whereKey($user->id)->lockForUpdate()->value('id');

            return $callback($user->twoFactor()->first());
        });

        $user->unsetRelation('twoFactor');

        return $result;
    }

    private function spendAppCode(TwoFactorAuthentication $twoFactor, #[SensitiveParameter] string $code): bool
    {
        if (! $this->looksLikeAppCode($code)) {
            return false;
        }

        // Zero rather than null: with null the library answers true instead of the matching step.
        $step = $this->google2fa->verifyKeyNewer(
            $twoFactor->secret,
            $code,
            $twoFactor->last_used_step ?? 0,
            self::DRIFT_STEPS,
            intdiv(now()->getTimestamp(), $this->google2fa->getKeyRegeneration()),
        );

        if ($step === false) {
            return false;
        }

        return $twoFactor->update(['last_used_step' => $step]);
    }

    private function spendRecoveryCode(TwoFactorAuthentication $twoFactor, #[SensitiveParameter] string $code): bool
    {
        $hash = $this->hashRecoveryCode($code);
        $stored = $twoFactor->recovery_codes ?? [];
        // No early exit: the duration does not depend on which code matches.
        $unused = array_filter($stored, fn (string $candidate): bool => ! hash_equals($candidate, $hash));

        if (count($unused) === count($stored)) {
            return false;
        }

        return $twoFactor->update(['recovery_codes' => array_values($unused)]);
    }

    /** @return list<string> */
    private function replaceRecoveryCodes(TwoFactorAuthentication $twoFactor): array
    {
        $randomizer = new Randomizer;
        $codes = array_map(
            fn (): string => $randomizer->getBytesFromString(self::RECOVERY_CODE_ALPHABET, self::RECOVERY_CODE_LENGTH),
            range(1, self::RECOVERY_CODE_COUNT),
        );

        $twoFactor->update(['recovery_codes' => array_map($this->hashRecoveryCode(...), $codes)]);

        return array_map(fn (string $code): string => implode('-', str_split($code, 4)), $codes);
    }

    /** A fast hash is enough for a random code of this length; it is no user-chosen password. */
    private function hashRecoveryCode(#[SensitiveParameter] string $code): string
    {
        return hash('sha256', $code);
    }

    private function looksLikeAppCode(#[SensitiveParameter] string $code): bool
    {
        return preg_match('/\A\d{6}\z/', $code) === 1;
    }

    /** People type "123 456", "ABCD-EFGH…" or paste a code with a trailing space. */
    private function normalize(#[SensitiveParameter] string $code): string
    {
        return strtolower((string) preg_replace('/[\s-]+/', '', $code));
    }

    /**
     * Counts the attempt before checking it, so that parallel requests cannot outrun the limit.
     * The hourly limit keeps a stolen password from trying codes around the clock.
     */
    private function throttle(User $user, string $ip): void
    {
        $limits = [
            ["two-factor:account:{$user->id}:minute", 5, 60],
            ["two-factor:address:{$ip}", 10, 60],
            ["two-factor:account:{$user->id}:hour", 20, 3600],
        ];

        foreach ($limits as [$key, $maxAttempts, $seconds]) {
            if (RateLimiter::hit($key, $seconds) > $maxAttempts) {
                $minutes = max(1, (int) ceil(RateLimiter::availableIn($key) / 60));

                throw ValidationException::withMessages([
                    'code' => 'Too many attempts. Try again in '.$minutes.' '.($minutes === 1 ? 'minute' : 'minutes').'.',
                ]);
            }
        }
    }
}
