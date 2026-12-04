@if (session('success'))
    <p class="notice notice-ok" role="status">{{ session('success') }}</p>
@endif
@if (session('error'))
    <p class="notice notice-bad" role="alert">{{ session('error') }}</p>
@endif
@if (session('notice'))
    <p class="notice notice-info" role="status">{{ session('notice') }}</p>
@endif
