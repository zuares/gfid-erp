@extends('layouts.app')

@section('title', 'Profil & Password')

@push('head')
<style>
    .profile-page {
        width: 100%;
        max-width: 760px;
        margin-inline: auto;
        padding: .25rem 0 2rem;
    }

    .profile-hero,
    .profile-card {
        border: 1px solid var(--line, #e2e8f0);
        border-radius: 16px;
        background: var(--card, #fff);
        box-shadow: 0 8px 24px rgba(15, 23, 42, .035);
    }

    .profile-hero {
        display: flex;
        align-items: center;
        gap: .9rem;
        padding: 1.1rem 1.2rem;
        margin-bottom: 1rem;
    }

    .profile-avatar {
        display: grid;
        flex: 0 0 auto;
        place-items: center;
        width: 48px;
        height: 48px;
        border-radius: 14px;
        color: #fff;
        background: var(--accent, #2563eb);
        font-size: 1.25rem;
        font-weight: 900;
    }

    .profile-title { margin: 0; color: var(--text, #0f172a); font-size: 1.05rem; font-weight: 900; }
    .profile-subtitle { margin: .2rem 0 0; color: var(--muted, #64748b); font-size: .78rem; }
    .profile-card { padding: 1.15rem 1.2rem; }
    .profile-card h2 { margin: 0; color: var(--text, #0f172a); font-size: .95rem; font-weight: 900; }
    .profile-card-copy { margin: .25rem 0 1rem; color: var(--muted, #64748b); font-size: .78rem; line-height: 1.5; }
    .profile-field { margin-bottom: .9rem; }
    .profile-field label { display: block; margin-bottom: .35rem; color: var(--text, #0f172a); font-size: .75rem; font-weight: 850; }
    .profile-field .form-control { min-height: 40px; border-color: var(--line, #e2e8f0); border-radius: 10px; box-shadow: none; font-size: .86rem; }
    .profile-field .form-control:focus { border-color: var(--accent, #2563eb); box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent, #2563eb) 18%, transparent); }
    .profile-help { margin-top: .3rem; color: var(--muted, #64748b); font-size: .7rem; }
    .profile-alert { display: flex; gap: .5rem; align-items: flex-start; margin-bottom: 1rem; padding: .75rem .85rem; border: 1px solid; border-radius: 10px; font-size: .78rem; line-height: 1.45; }
    .profile-alert-success { color: #166534; background: #f0fdf4; border-color: #bbf7d0; }
    .profile-alert-error { color: #991b1b; background: #fef2f2; border-color: #fecaca; }
    .profile-actions { display: flex; justify-content: flex-end; margin-top: 1rem; padding-top: .9rem; border-top: 1px solid var(--line, #e2e8f0); }
    .profile-button { display: inline-flex; align-items: center; justify-content: center; gap: .4rem; min-height: 38px; padding: .45rem .9rem; border: 1px solid #0f172a; border-radius: 9px; color: #fff; background: #0f172a; font-size: .78rem; font-weight: 850; }
    .profile-button:hover { color: #fff; background: #1e293b; }
    @media (max-width: 520px) { .profile-hero, .profile-card { padding-inline: .9rem; } .profile-actions .profile-button { width: 100%; } }
</style>
@endpush

@section('content')
<div class="profile-page">
    <section class="profile-hero" aria-labelledby="profile-title">
        <div class="profile-avatar" aria-hidden="true"><i class="bi bi-person"></i></div>
        <div>
            <h1 id="profile-title" class="profile-title">Profil & password</h1>
            <p class="profile-subtitle">{{ $user->name ?: ($user->email ?: $user->employee_code) }}</p>
        </div>
    </section>

    @if(session('success'))
        <div class="profile-alert profile-alert-success" role="status">
            <i class="bi bi-check-circle-fill" aria-hidden="true"></i>
            <span>{{ session('success') }}</span>
        </div>
    @endif

    @if($errors->any())
        <div class="profile-alert profile-alert-error" role="alert">
            <i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i>
            <div>{{ $errors->first() }}</div>
        </div>
    @endif

    <section class="profile-card" aria-labelledby="password-title">
        <h2 id="password-title">Ubah password</h2>
        <p class="profile-card-copy">Masukkan password lama untuk mengonfirmasi perubahan. Password baru minimal 8 karakter.</p>

        <form method="POST" action="{{ route('profile.password.update') }}">
            @csrf
            @method('PUT')

            <div class="profile-field">
                <label for="current_password">Password lama</label>
                <input id="current_password" name="current_password" type="password" class="form-control" autocomplete="current-password" required autofocus>
            </div>

            <div class="profile-field">
                <label for="password">Password baru</label>
                <input id="password" name="password" type="password" class="form-control" autocomplete="new-password" minlength="8" required>
                <div class="profile-help">Gunakan kombinasi yang tidak mudah ditebak dan jangan dipakai ulang di layanan lain.</div>
            </div>

            <div class="profile-field mb-0">
                <label for="password_confirmation">Konfirmasi password baru</label>
                <input id="password_confirmation" name="password_confirmation" type="password" class="form-control" autocomplete="new-password" minlength="8" required>
            </div>

            <div class="profile-actions">
                <button type="submit" class="profile-button"><i class="bi bi-shield-lock" aria-hidden="true"></i>Simpan password</button>
            </div>
        </form>
    </section>
</div>
@endsection
