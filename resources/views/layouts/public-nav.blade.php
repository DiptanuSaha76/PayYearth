<header class="sticky top-0 z-30 bg-white/90 backdrop-blur-md border-b border-slate-200/70 transition-shadow" id="site-header">
    <div class="mx-auto max-w-6xl px-4 sm:px-6 h-16 flex items-center justify-between">
        <a href="{{ route('home') }}"><x-logo /></a>
        <nav class="hidden md:flex items-center gap-8 text-sm font-medium text-slate-600">
            <a href="{{ route('home') }}#product" class="hover:text-slate-900 transition-colors">Product</a>
            <a href="{{ route('home') }}#how-it-works" class="hover:text-slate-900 transition-colors">How it works</a>
            <a href="{{ route('home') }}#integration" class="hover:text-slate-900 transition-colors">Integration</a>
            <a href="{{ route('docs') }}" class="hover:text-slate-900 transition-colors">Developers</a>
        </nav>
        <div class="flex items-center gap-2">
            @auth
                <a href="{{ route('dashboard') }}" class="btn btn-primary">Dashboard <x-icon name="arrow-right" class="w-4 h-4" /></a>
            @else
                <a href="{{ route('login') }}" class="btn btn-ghost hidden sm:inline-flex">Merchant Login</a>
                @if (config('auth.allow_registration', false))
                    <a href="{{ route('register') }}" class="btn btn-primary">Get started <x-icon name="arrow-right" class="w-4 h-4" /></a>
                @endif
            @endauth
        </div>
    </div>
</header>
<script nonce="{{ $csp_nonce }}">
    const hdr = document.getElementById('site-header');
    window.addEventListener('scroll', () => hdr.classList.toggle('shadow-sm', window.scrollY > 10), { passive: true });
</script>
