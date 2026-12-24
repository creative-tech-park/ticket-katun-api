<?php

use App\Models\Customer;
use App\Services\Sms\LogSmsGateway;
use Illuminate\Support\Facades\Password;

function signUp($test, array $extra = [])
{
    return $test->postJson('/api/v1/auth/register', array_merge([
        'name' => 'Rina', 'email' => 'rina@x.test', 'phone' => '01755500071', 'password' => 'Password123!',
    ], $extra));
}

function smsLogin($test, string $phone)
{
    $test->postJson('/api/v1/auth/otp/request', ['identifier' => $phone])->assertOk();
    preg_match('/\b(\d{6})\b/', end(LogSmsGateway::$sent)['text'] ?? json_encode(end(LogSmsGateway::$sent)), $m);

    return $test->postJson('/api/v1/auth/otp/verify', ['identifier' => $phone, 'code' => $m[1]])->assertOk();
}

function passwordLogin($test, string $login, string $password = 'Password123!')
{
    return $test->postJson('/api/v1/auth/login', ['portal' => 'customer', 'login' => $login, 'password' => $password]);
}

it('signs a customer up with a password, then logs in with the e-mail or the phone', function () {
    signUp($this)->assertCreated()->assertJsonPath('user.type', 'customer')->assertJsonPath('user.has_password', true);
    passwordLogin($this, 'rina@x.test')->assertOk();
    passwordLogin($this, '01755500071')->assertOk();
    expect(passwordLogin($this, 'rina@x.test', 'wrong-password')->status())->toBe(422);
});

it('says which field is already registered', function () {
    signUp($this)->assertCreated();
    signUp($this, ['phone' => '01755500072'])->assertStatus(422)->assertJsonPath('error.code', 'EMAIL_TAKEN')->assertJsonPath('error.details.fields.email.0', 'This e-mail is already registered.');
    signUp($this, ['email' => 'other@x.test'])->assertStatus(422)->assertJsonPath('error.code', 'PHONE_TAKEN')->assertJsonStructure(['error' => ['details' => ['fields' => ['phone']]]]);
    signUp($this, ['email' => 'other@x.test', 'phone' => '12345'])->assertStatus(422)->assertJsonPath('error.code', 'INVALID_PHONE');
});

it('lets an organizer also have a customer account with the same e-mail', function () {
    $this->user(['email' => 'rina@x.test', 'phone' => '+8801755500071']);
    signUp($this)->assertCreated();
});

it('locks out whoever registered a phone first once its real owner proves it', function () {
    // The attacker signs up with the victim's phone and their own e-mail.
    $attackerToken = signUp($this, ['email' => 'attacker@x.test'])->json('auth.token');
    expect($attackerToken)->toBeString();

    smsLogin($this, '01755500071')->assertJsonPath('set_password', true)->assertJsonPath('user.has_password', false);
    expect(passwordLogin($this, '01755500071')->status())->toBe(422)
        ->and(passwordLogin($this, 'attacker@x.test')->status())->toBe(422);
    $this->bearer($attackerToken)->getJson('/api/v1/auth/me')->assertStatus(401);
    expect(Customer::query()->where('phone', '+8801755500071')->first()->email)->toBeNull(); // no password reset by the attacker either
});

it('gives the owner a separate account when the phone sits on somebody else\'s proven account', function () {
    signUp($this, ['email' => 'attacker@x.test'])->assertCreated();
    $attacker = Customer::query()->where('email', 'attacker@x.test')->first();
    $attacker->forceFill(['email_verified_at' => now()])->save();

    smsLogin($this, '01755500071')->assertJsonPath('created', true);
    expect($attacker->fresh()->phone)->toBeNull()
        ->and(Customer::query()->where('phone', '+8801755500071')->value('id'))->not->toBe($attacker->id);
});

it('keeps the password of a customer whose phone is already verified', function () {
    signUp($this)->assertCreated();
    Customer::query()->where('email', 'rina@x.test')->first()->forceFill(['phone_verified_at' => now()])->save();
    expect(smsLogin($this, '01755500071')->json('set_password'))->toBeNull();
    passwordLogin($this, 'rina@x.test')->assertOk();
});

it('treats a password reset link as proof of the e-mail', function () {
    signUp($this)->assertCreated();
    $user = Customer::query()->where('email', 'rina@x.test')->first();
    $token = Password::broker('customers')->createToken($user);
    $this->postJson('/api/v1/auth/reset-password', ['portal' => 'customer', 'token' => $token, 'email' => 'rina@x.test', 'password' => 'NewPassword123!'])->assertOk();
    expect($user->fresh()->email_verified_at)->not->toBeNull();
    passwordLogin($this, 'rina@x.test', 'NewPassword123!')->assertOk();
});
