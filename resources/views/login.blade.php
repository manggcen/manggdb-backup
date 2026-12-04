@extends('manggdb-backup::layout')

@section('title', 'Masuk')

@section('content')
<div class="login">
    <p class="login-brand"><span class="brand">manggdb-backup</span> <span class="app-name">{{ config('manggdb-backup.name') }}</span></p>
    <div class="box">
        <h1>Masuk ke panel backup</h1>
        <p class="muted small">Masukkan password panel yang dibuat saat instalasi.</p>

        <form method="post" action="{{ route('manggdb-backup.login.submit') }}" class="stack">
            @csrf
            <div>
                <label for="password">Password panel</label>
                <input type="password" id="password" name="password" required autofocus autocomplete="current-password"
                       @error('password') aria-invalid="true" aria-describedby="password-error" @enderror>
                @error('password')<p class="error" id="password-error">{{ $message }}</p>@enderror
            </div>
            <button type="submit" class="btn btn-primary">Masuk ke panel</button>
        </form>
    </div>
    <p class="muted small">Lupa password? Jalankan di server: <span class="mono command">php artisan manggdb-backup:panel password</span></p>
</div>
@endsection
