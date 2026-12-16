<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

it('allows an authenticated admin to change their password', function () {
    $user = User::factory()->create([
        'employee_code' => 'PWD-TEST-1',
        'password' => Hash::make('old-password'),
        'role' => 'owner',
    ]);

    $this->actingAs($user)
        ->put(route('profile.password.update'), [
            'current_password' => 'old-password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHas('success', 'Password berhasil diubah.');

    expect(Hash::check('new-password-123', $user->fresh()->password))->toBeTrue();
});

it('does not change the password when the old password is wrong', function () {
    $user = User::factory()->create([
        'employee_code' => 'PWD-TEST-2',
        'password' => Hash::make('old-password'),
        'role' => 'owner',
    ]);

    $this->actingAs($user)
        ->from(route('profile.edit'))
        ->put(route('profile.password.update'), [
            'current_password' => 'wrong-password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])
        ->assertRedirect(route('profile.edit'))
        ->assertSessionHasErrors('current_password');

    expect(Hash::check('old-password', $user->fresh()->password))->toBeTrue();
});

it('requires authentication to access the profile', function () {
    $this->get(route('profile.edit'))
        ->assertRedirect(route('login'));
});
