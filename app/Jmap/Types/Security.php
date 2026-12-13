<?php

namespace App\Jmap\Types;

use App\Auth\TrustedDevices;
use App\Http\Middleware\RequireTwoFactor;
use App\Jmap\MethodError;
use App\Jmap\Session;
use App\User;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Actions\ConfirmTwoFactorAuthentication;
use Laravel\Fortify\Actions\DisableTwoFactorAuthentication;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;
use Laravel\Fortify\Actions\GenerateNewRecoveryCodes;
use Laravel\Fortify\Fortify;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * A user's security (js/app/security.js), by the user's ID: two-factor authentication, passkeys and
 * remembered devices. Users manage their own, with Laravel Fortify's and Laravel Passkeys' actions;
 * admins see anyone's and reset it, for someone who lost their phone. Every method needs the
 * password confirmed recently (App\Auth\PasswordConfirmation, UserAccount/confirmPassword): until
 * then it's refused with passwordRequired.
 */
class Security extends Type
{
    const PROPERTIES = ['id', 'twoFactor', 'twoFactorRequired', 'mustTurnOn', 'setup', 'trustedDevices', 'passkeys', 'mayReset'];

    /**
     * One's own (ids: null) or, for admins, anyone's.
     */
    public function get(array $arguments)
    {
        $this->passwordConfirmed();
        $ids = $this->ids($arguments, true) ?? [(string) $this->user->id];
        $properties = $this->properties($arguments);
        $objects = [];
        foreach (User::nonDeleted()->whereIn('id', array_filter($ids, 'ctype_digit') ?: [0])->get() as $user) {
            if ($user->id == $this->user->id || $this->user->isAdmin()) {
                $objects[$user->id] = $this->object($user);
            }
        }

        return $this->found($objects, $ids, $properties, substr(sha1(json_encode($objects)), 0, 16));
    }

    /**
     * Turns two-factor authentication on, to be confirmed with a code (confirmTwoFactor): a secret
     * and recovery codes, whose QR code and key Security/get then gives as setup.
     */
    public function turnOnTwoFactor(array $arguments)
    {
        $this->passwordConfirmed();
        app(EnableTwoFactorAuthentication::class)($this->user);

        return ['accountId' => Session::ACCOUNT_ID];
    }

    /**
     * Finishes turning it on with a code from the app ({code}): {confirmed, recoveryCodes, messages}.
     */
    public function confirmTwoFactor(array $arguments)
    {
        $this->passwordConfirmed();
        try {
            app(ConfirmTwoFactorAuthentication::class)($this->user, is_string($arguments['code'] ?? null) ? trim($arguments['code']) : '');
        } catch (ValidationException $e) {
            return ['accountId' => Session::ACCOUNT_ID, 'confirmed' => false, 'recoveryCodes' => null, 'messages' => ['code' => $e->errors()['code'][0]]];
        }

        return ['accountId' => Session::ACCOUNT_ID, 'confirmed' => true, 'recoveryCodes' => $this->user->recoveryCodes(), 'messages' => []];
    }

    /**
     * Turns two-factor authentication off, or stops turning it on; not off when it's required.
     */
    public function turnOffTwoFactor(array $arguments)
    {
        $this->passwordConfirmed();
        if (config('app.two_factor_required') && $this->user->hasEnabledTwoFactorAuthentication()) {
            throw new MethodError('forbidden', 'Two-factor authentication is required.');
        }
        app(DisableTwoFactorAuthentication::class)($this->user);

        return ['accountId' => Session::ACCOUNT_ID];
    }

    /**
     * The recovery codes, new ones with renew: true. Each logs in once, for a lost phone.
     */
    public function recoveryCodes(array $arguments)
    {
        $this->passwordConfirmed();
        if (!$this->user->hasEnabledTwoFactorAuthentication()) {
            throw new MethodError('forbidden', 'Two-factor authentication is off.');
        }
        if (($arguments['renew'] ?? false) === true) {
            app(GenerateNewRecoveryCodes::class)($this->user);
        }

        return ['accountId' => Session::ACCOUNT_ID, 'recoveryCodes' => $this->user->recoveryCodes()];
    }

    /**
     * Forgets the remembered devices: each asks for a code again.
     */
    public function forgetDevices(array $arguments)
    {
        $this->passwordConfirmed();
        TrustedDevices::forget($this->user);

        return ['accountId' => Session::ACCOUNT_ID];
    }

    /**
     * An admin turns off a user's two-factor authentication and removes their passkeys and
     * remembered devices ({userId}), for someone who lost their phone: they log in with their
     * password only, and set it up again.
     */
    public function reset(array $arguments)
    {
        $this->passwordConfirmed();
        $id = $arguments['userId'] ?? null;
        $user = is_string($id) && ctype_digit($id) ? User::nonDeleted()->find($id) : null;
        if (!$user) {
            throw new MethodError('invalidArguments', 'userId is a user\'s ID.');
        }
        if (!$this->mayReset($user)) {
            throw new MethodError('forbidden');
        }

        $user->forceFill([
            'two_factor_secret'         => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at'   => null,
        ])->save();
        $user->passkeys()->delete();
        TrustedDevices::forget($user);

        return ['accountId' => Session::ACCOUNT_ID];
    }

    /**
     * Options for a new passkey (navigator.credentials.create()), kept in the session for addPasskey.
     */
    public function passkeyOptions(array $arguments)
    {
        $this->passwordConfirmed();
        $options = app(GenerateRegistrationOptions::class)($this->user);
        session()->put('passkey.registration_options', WebAuthn::toJson($options));

        return ['accountId' => Session::ACCOUNT_ID, 'options' => WebAuthn::toBrowserArray($options)];
    }

    /**
     * Adds the passkey the browser made with passkeyOptions' options ({name, credential}, the
     * credential as PublicKeyCredential.toJSON() gives it): {added, id}.
     */
    public function addPasskey(array $arguments)
    {
        $this->passwordConfirmed();
        $name = is_string($arguments['name'] ?? null) ? trim($arguments['name']) : '';
        if ($name === '' || mb_strlen($name) > 255 || !is_array($arguments['credential'] ?? null)) {
            throw new MethodError('invalidArguments', 'A name (at most 255 characters) and the credential.');
        }
        $options = session()->pull('passkey.registration_options');
        if (!$options) {
            return ['accountId' => Session::ACCOUNT_ID, 'added' => false, 'id' => null];
        }
        try {
            $passkey = app(StorePasskey::class)(
                $this->user,
                $name,
                WebAuthn::fromJson(json_encode($arguments['credential']), PublicKeyCredential::class),
                WebAuthn::fromJson($options, PublicKeyCredentialCreationOptions::class)
            );
        } catch (\Throwable $e) {
            // Not a credential, not made with these options, or already added.
            return ['accountId' => Session::ACCOUNT_ID, 'added' => false, 'id' => null];
        }

        return ['accountId' => Session::ACCOUNT_ID, 'added' => true, 'id' => (string) $passkey->id];
    }

    /**
     * Removes one of one's own passkeys ({passkeyId}).
     */
    public function removePasskey(array $arguments)
    {
        $this->passwordConfirmed();
        $id = $arguments['passkeyId'] ?? null;
        $passkey = is_string($id) && ctype_digit($id) ? $this->user->passkeys()->find($id) : null;
        if (!$passkey) {
            throw new MethodError('notFound');
        }
        app(DeletePasskey::class)($this->user, $passkey);

        return ['accountId' => Session::ACCOUNT_ID];
    }

    protected function object(User $user)
    {
        $own = $user->id == $this->user->id;
        $two_factor = $user->hasEnabledTwoFactorAuthentication() ? 'on' : ($user->two_factor_secret ? 'setup' : 'off');

        return [
            'id'                => (string) $user->id,
            'twoFactor'         => $two_factor,
            'twoFactorRequired' => (bool) config('app.two_factor_required'),
            'mustTurnOn'        => $own && RequireTwoFactor::mustTurnOn($user),
            // Turned on and to be confirmed: the QR code and key for the authenticator app.
            'setup'             => $own && $two_factor == 'setup' ? [
                'qrCode' => $user->twoFactorQrCodeSvg(),
                'key'    => trim(chunk_split(Fortify::currentEncrypter()->decrypt($user->two_factor_secret), 4, ' ')),
            ] : null,
            'trustedDevices'    => TrustedDevices::count($user),
            'passkeys'          => $user->passkeys()->orderBy('id')->get()->map(fn ($passkey) => [
                'id'         => (string) $passkey->id,
                'name'       => $passkey->name,
                'createdAt'  => self::date($passkey->created_at),
                'lastUsedAt' => self::date($passkey->last_used_at),
            ])->all(),
            'mayReset'          => $this->mayReset($user),
        ];
    }

    /**
     * An admin resets their own or someone's they outrank: not another admin's (that would hand
     * over their account).
     */
    protected function mayReset(User $user)
    {
        return $this->user->isAdmin() && ($user->id == $this->user->id || $this->user->outranks($user));
    }
}
