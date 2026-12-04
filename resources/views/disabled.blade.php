@extends('manggdb-backup::layout')

@section('title', 'Panel dimatikan')

@section('content')
<div class="login">
    <div class="box">
        <h1>Panel dimatikan</h1>
        <p>Alamat panel ini sekarang menampilkan halaman tidak ditemukan. Backup otomatis tetap berjalan.</p>
        <p>Untuk menyalakan lagi, jalankan di server:</p>
        <p class="mono">php artisan manggdb-backup:panel on</p>
    </div>
</div>
@endsection
