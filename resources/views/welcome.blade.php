@extends('layouts.base')
@section('title', 'UPI payment infrastructure for Indian merchants')
@section('meta_description', 'PayYearth lets merchants collect UPI payments with dynamic QR checkout, automated payment verification, signed webhooks and a developer API — with funds going directly to the merchant\'s own UPI account.')

@php
    $appName = config('app.name', 'PayYearth');
    $canRegister = (bool) config('auth.allow_registration', false);
    $supportEmail = config('app.support_email');
    $getStartedUrl = $canRegister ? route('register') : '#get-started';
    $apiBase = \App\Support\Domains::apiBase();
    $apiPath = (string) parse_url($apiBase, PHP_URL_PATH);
    $checkoutBase = \App\Support\Domains::checkoutBase();
@endphp

@push('head')
<style>
    html { scroll-behavior: smooth; scroll-padding-top: 5rem; }
    .py-hero-mesh {
        background:
            radial-gradient(800px circle at 85% -10%, rgb(99 102 241 / .45), transparent 60%),
            radial-gradient(700px circle at -10% 110%, rgb(13 148 136 / .35), transparent 60%),
            radial-gradient(500px circle at 50% 50%, rgb(67 56 202 / .18), transparent 70%);
    }
    .py-grid {
        background-image: linear-gradient(rgb(255 255 255 / .06) 1px, transparent 1px), linear-gradient(90deg, rgb(255 255 255 / .06) 1px, transparent 1px);
        background-size: 44px 44px;
        mask-image: radial-gradient(ellipse at 50% 0%, black 30%, transparent 75%);
    }
    .py-tab[aria-selected="true"] { background: rgb(255 255 255 / .08); color: #fff; }
    @media (prefers-reduced-motion: no-preference) {
        .py-float { animation: py-float 6s ease-in-out infinite; }
        @keyframes py-float { 0%,100% { transform: translateY(0) } 50% { transform: translateY(-6px) } }
        .py-pulse-ring { animation: py-pulse 2.4s cubic-bezier(.4,0,.6,1) infinite; }
        @keyframes py-pulse { 0% { box-shadow: 0 0 0 0 rgb(110 231 183 / .55) } 70%,100% { box-shadow: 0 0 0 10px rgb(110 231 183 / 0) } }
    }
</style>
@endpush

@section('body')
<div class="bg-white">

    {{-- ── Navigation ─────────────────────────────────────────────────────── --}}
    <header id="py-header" class="fixed inset-x-0 top-0 z-40 transition-colors duration-200">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between gap-4">
            <a href="{{ route('home') }}" class="shrink-0" aria-label="{{ $appName }} home">
                <span class="py-logo-dark block"><x-logo dark /></span>
                <span class="py-logo-light hidden"><x-logo /></span>
            </a>
            <nav class="hidden lg:flex items-center gap-8 text-sm font-medium" aria-label="Primary">
                <a href="#product" class="py-nav-link text-slate-300 hover:text-white transition-colors">Product</a>
                <a href="#how-it-works" class="py-nav-link text-slate-300 hover:text-white transition-colors">How it works</a>
                <a href="#verification" class="py-nav-link text-slate-300 hover:text-white transition-colors">Verification</a>
                <a href="#developers" class="py-nav-link text-slate-300 hover:text-white transition-colors">Developers</a>
                <a href="#integration" class="py-nav-link text-slate-300 hover:text-white transition-colors">Integration</a>
                <a href="{{ route('docs') }}" class="py-nav-link text-slate-300 hover:text-white transition-colors">API Docs</a>
            </nav>
            <div class="flex items-center gap-2">
                @auth
                    <a href="{{ route('dashboard') }}" class="btn bg-white text-slate-900 hover:bg-slate-100 shadow-sm">Dashboard <x-icon name="arrow-right" class="w-4 h-4" /></a>
                @else
                    <a href="{{ route('login') }}" class="py-login btn hidden sm:inline-flex text-slate-200 ring-1 ring-inset ring-white/20 hover:bg-white/10">Merchant Login</a>
                    <a href="{{ $getStartedUrl }}" class="btn bg-emerald-400 text-slate-950 hover:bg-emerald-300 shadow-sm shadow-emerald-500/30 hidden sm:inline-flex">Get Started <x-icon name="arrow-right" class="w-4 h-4" /></a>
                @endauth
                <button type="button" id="py-menu-btn" class="py-menu-btn lg:hidden grid place-items-center w-10 h-10 rounded-lg text-white hover:bg-white/10" aria-controls="py-mobile-menu" aria-expanded="false" aria-label="Open menu">
                    <x-icon name="menu" class="w-6 h-6" />
                </button>
            </div>
        </div>
        <div id="py-mobile-menu" class="hidden lg:hidden border-t border-slate-200 bg-white shadow-lg">
            <nav class="mx-auto max-w-7xl px-4 sm:px-6 py-4 grid gap-1 text-sm font-medium text-slate-700" aria-label="Mobile">
                @foreach ([['#product', 'Product'], ['#how-it-works', 'How it works'], ['#verification', 'Verification'], ['#developers', 'Developers'], ['#integration', 'Integration'], [route('docs'), 'API Docs']] as [$href, $label])
                    <a href="{{ $href }}" class="rounded-lg px-3 py-2.5 hover:bg-slate-50" data-close-menu>{{ $label }}</a>
                @endforeach
                @guest
                    <div class="mt-3 grid grid-cols-2 gap-2">
                        <a href="{{ route('login') }}" class="btn btn-secondary">Merchant Login</a>
                        <a href="{{ $getStartedUrl }}" class="btn btn-primary" data-close-menu>Get Started</a>
                    </div>
                @endguest
            </nav>
        </div>
    </header>

    {{-- ── Hero ───────────────────────────────────────────────────────────── --}}
    <section class="relative overflow-hidden bg-slate-950 text-white">
        <div class="py-hero-mesh absolute inset-0"></div>
        <div class="py-grid absolute inset-0"></div>
        <div class="relative mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 pt-32 pb-20 lg:pt-40 lg:pb-28 grid lg:grid-cols-12 gap-14 items-center">
            <div class="lg:col-span-6">
                <div class="inline-flex items-center gap-2 rounded-full bg-white/5 px-3 py-1 text-xs font-semibold text-emerald-200 ring-1 ring-inset ring-white/15">
                    <span class="py-pulse-ring h-2 w-2 rounded-full bg-emerald-300"></span>
                    UPI payment infrastructure for Indian merchants
                </div>
                <h1 class="mt-6 text-4xl sm:text-5xl lg:text-[3.4rem] font-extrabold tracking-tight leading-[1.05]">
                    Collect UPI payments.<br>
                    <span class="bg-gradient-to-r from-indigo-300 via-sky-300 to-emerald-300 bg-clip-text text-transparent">Confirm them automatically.</span>
                </h1>
                <p class="mt-6 text-lg text-slate-300 max-w-xl leading-relaxed">
                    {{ $appName }} gives every order a dynamic UPI QR and hosted checkout, verifies the payment through your connected provider, and notifies your backend with signed webhooks. Money goes straight to your own UPI account.
                </p>
                <div class="mt-9 flex flex-wrap gap-3">
                    <a href="{{ $getStartedUrl }}" class="btn btn-lg bg-emerald-400 text-slate-950 hover:bg-emerald-300 shadow-lg shadow-emerald-500/25">Get Started <x-icon name="arrow-right" class="w-5 h-5" /></a>
                    @auth
                        <a href="{{ route('dashboard') }}" class="btn btn-lg bg-white/10 text-white ring-1 ring-inset ring-white/20 hover:bg-white/15">Open Dashboard</a>
                    @else
                        <a href="{{ route('login') }}" class="btn btn-lg bg-white/10 text-white ring-1 ring-inset ring-white/20 hover:bg-white/15"><x-icon name="lock" class="w-5 h-5" /> Merchant Login</a>
                    @endauth
                </div>
                <dl class="mt-12 grid grid-cols-1 sm:grid-cols-3 gap-6 max-w-xl text-sm">
                    @foreach ([
                        ['banknotes', 'Direct to your UPI', 'No pooled or held funds'],
                        ['shield', 'HMAC-signed webhooks', 'Timestamped, replay-safe'],
                        ['code', 'Live + Sandbox', 'Separate keys and data'],
                    ] as [$icon, $title, $text])
                        <div class="flex gap-3">
                            <x-icon :name="$icon" class="w-5 h-5 mt-0.5 text-emerald-300 shrink-0" />
                            <div><dt class="font-semibold text-white">{{ $title }}</dt><dd class="text-slate-400">{{ $text }}</dd></div>
                        </div>
                    @endforeach
                </dl>
            </div>

            {{-- Product preview (illustrative) --}}
            <div class="lg:col-span-6 relative">
                <div class="absolute -inset-6 rounded-[2rem] bg-gradient-to-tr from-indigo-500/25 via-sky-400/10 to-emerald-400/20 blur-2xl"></div>
                <div class="relative grid sm:grid-cols-5 gap-4 items-end">
                    {{-- Checkout card --}}
                    <div class="sm:col-span-3 py-float rounded-2xl bg-white text-slate-900 shadow-2xl ring-1 ring-white/10 overflow-hidden">
                        <div class="bg-slate-900 text-white px-5 py-4 flex items-center justify-between">
                            <div class="flex items-center gap-3">
                                <span class="grid place-items-center w-9 h-9 rounded-full bg-white/10 text-sm font-bold">YS</span>
                                <div><div class="text-[11px] text-slate-400">Paying to</div><div class="text-sm font-semibold">Your Store</div></div>
                            </div>
                            <div class="text-right"><div class="text-[11px] text-slate-400">Amount</div><div class="font-bold tabular-nums">₹1,499.00</div></div>
                        </div>
                        <div class="p-5 flex flex-col items-center">
                            <div class="p-2.5 rounded-xl ring-1 ring-slate-200 bg-white">
                                <svg viewBox="0 0 29 29" class="w-36 h-36" shape-rendering="crispEdges" role="img" aria-label="Illustrative QR code">
                                    @php
                                        mt_srand(21);
                                        $finder = fn ($x, $y) => ($x < 8 && $y < 8) || ($x > 20 && $y < 8) || ($x < 8 && $y > 20);
                                    @endphp
                                    @foreach ([[0, 0], [22, 0], [0, 22]] as [$fx, $fy])
                                        <rect x="{{ $fx }}" y="{{ $fy }}" width="7" height="7" fill="#0f172a"/><rect x="{{ $fx + 1 }}" y="{{ $fy + 1 }}" width="5" height="5" fill="white"/><rect x="{{ $fx + 2 }}" y="{{ $fy + 2 }}" width="3" height="3" fill="#4338ca"/>
                                    @endforeach
                                    @for ($y = 0; $y < 29; $y++)
                                        @for ($x = 0; $x < 29; $x++)
                                            @if (! $finder($x, $y) && mt_rand(0, 100) < 46)<rect x="{{ $x }}" y="{{ $y }}" width="1" height="1" fill="#0f172a"/>@endif
                                        @endfor
                                    @endfor
                                </svg>
                            </div>
                            <div class="mt-3 text-xs text-slate-500">Scan with any UPI app</div>
                            <div class="mt-3 w-full grid grid-cols-4 gap-1.5">
                                @foreach ([['GPay', 'images/upi/gpay.png'], ['PhonePe', 'images/upi/phonepe.png'], ['Paytm', 'images/upi/paytm.png'], ['BHIM', 'images/upi/bhim.png']] as [$app, $img])
                                    <span class="flex flex-col items-center gap-1 rounded-lg bg-slate-50 ring-1 ring-slate-200 py-1.5">
                                        <img src="{{ asset($img) }}" alt="" class="w-5 h-5 object-contain" loading="lazy">
                                        <span class="text-[10px] font-semibold text-slate-600">{{ $app }}</span>
                                    </span>
                                @endforeach
                            </div>
                            <div class="mt-4 w-full flex items-center justify-between rounded-lg bg-amber-50 ring-1 ring-amber-200 px-3 py-2 text-xs">
                                <span class="flex items-center gap-1.5 font-semibold text-amber-800"><x-icon name="clock" class="w-4 h-4" /> Waiting for payment</span>
                                <span class="font-mono text-amber-700 tabular-nums">14:32</span>
                            </div>
                        </div>
                    </div>
                    {{-- Event stack --}}
                    <div class="sm:col-span-2 space-y-3">
                        <div class="rounded-xl bg-white/10 backdrop-blur ring-1 ring-white/15 p-4">
                            <div class="flex items-center gap-2 text-xs text-slate-300"><x-icon name="search" class="w-4 h-4 text-sky-300" /> Status check</div>
                            <div class="mt-1.5 text-sm font-semibold">Provider confirmed credit</div>
                            <div class="mt-0.5 font-mono text-[11px] text-slate-400">UTR 4xxxxxxxxx21</div>
                        </div>
                        <div class="rounded-xl bg-white text-slate-900 shadow-xl p-4">
                            <div class="flex items-center gap-2">
                                <span class="grid place-items-center w-7 h-7 rounded-full bg-emerald-500 text-white"><x-icon name="check" class="w-4 h-4" /></span>
                                <div><div class="text-sm font-semibold">Order paid</div><div class="text-[11px] text-slate-500">₹1,499.00 · ORD…8N1L</div></div>
                            </div>
                        </div>
                        <div class="rounded-xl bg-slate-900/80 ring-1 ring-white/10 p-4 font-mono text-[11px] leading-relaxed text-slate-300">
                            <div><span class="text-sky-300">POST</span> /webhooks/payments</div>
                            <div class="text-slate-500">X-Event: order.paid</div>
                            <div class="text-slate-500">X-Signature: t=…,v1=…</div>
                            <div class="mt-1 text-emerald-300">← 200 OK</div>
                        </div>
                    </div>
                </div>
                <p class="relative mt-4 text-center text-[11px] text-slate-500">Product preview with sample data.</p>
            </div>
        </div>
    </section>

    {{-- ── Product introduction ───────────────────────────────────────────── --}}
    <section id="product" class="relative py-20 lg:py-28">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="max-w-3xl">
                <div class="text-sm font-semibold text-brand-600">The {{ $appName }} platform</div>
                <h2 class="mt-2 text-3xl sm:text-4xl font-bold tracking-tight text-slate-900">Everything between “Pay now” and “Order confirmed”.</h2>
                <p class="mt-4 text-lg text-slate-600 leading-relaxed">{{ $appName }} is a self-hosted UPI collection platform. You connect the UPI accounts you already own, create orders from your backend or dashboard, and {{ $appName }} handles the checkout, the status checks and the notifications — with a full audit trail for every transaction.</p>
            </div>
            <div class="mt-14 grid md:grid-cols-3 gap-6">
                @foreach ([
                    ['qr', 'Checkout', 'Hosted payment page with a dynamic UPI QR, app deep links on mobile, a live countdown and clear success, expiry and review states.', 'from-indigo-500 to-brand-700'],
                    ['refresh', 'Verification', 'Order status is checked against the provider you connect — Paytm PG, PhonePe PG or Paytm for Business — with manual UTR review as a fallback.', 'from-sky-500 to-indigo-600'],
                    ['link', 'Notification', 'Durable webhook outbox with signed, timestamped deliveries, event IDs and sequence numbers so your backend can process each event exactly once.', 'from-teal-500 to-emerald-600'],
                ] as [$icon, $title, $text, $grad])
                    <div class="relative rounded-2xl bg-white p-7 ring-1 ring-slate-200 shadow-card hover:shadow-lg transition-shadow">
                        <span class="grid place-items-center w-12 h-12 rounded-xl bg-gradient-to-br {{ $grad }} text-white shadow-md"><x-icon :name="$icon" class="w-6 h-6" /></span>
                        <div class="mt-6 text-xs font-semibold uppercase tracking-wider text-slate-400">Step {{ $loop->iteration }}</div>
                        <h3 class="mt-1 text-lg font-semibold text-slate-900">{{ $title }}</h3>
                        <p class="mt-2 text-sm text-slate-600 leading-relaxed">{{ $text }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- ── How it works ───────────────────────────────────────────────────── --}}
    <section id="how-it-works" class="bg-slate-50 border-y border-slate-200/70 py-20 lg:py-28">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="text-center max-w-2xl mx-auto">
                <div class="text-sm font-semibold text-brand-600">How it works</div>
                <h2 class="mt-2 text-3xl sm:text-4xl font-bold tracking-tight text-slate-900">From order to confirmed payment in four steps</h2>
            </div>
            <ol class="mt-16 relative grid gap-8 md:grid-cols-4">
                <div class="hidden md:block absolute top-6 left-[12.5%] right-[12.5%] h-px bg-gradient-to-r from-brand-200 via-sky-200 to-emerald-200" aria-hidden="true"></div>
                @foreach ([
                    ['building', 'Connect your UPI account', 'Add a business UPI ID or connect Paytm PG / PhonePe PG credentials in the dashboard. Credentials are stored encrypted.'],
                    ['plus', 'Create an order', 'Call POST '.$apiPath.'/orders from your backend, or create a payment link from the dashboard and share it.'],
                    ['phone', 'Customer pays', 'The customer scans the dynamic QR or taps their UPI app. The exact amount and a unique reference are pre-filled.'],
                    ['check-circle', 'You get notified', 'Once the provider confirms the payment, the order is marked paid and a signed order.paid webhook is sent.'],
                ] as [$icon, $title, $text])
                    <li class="relative text-center md:px-2">
                        <span class="relative mx-auto grid place-items-center w-12 h-12 rounded-full bg-white ring-1 ring-slate-200 shadow-sm text-brand-700">
                            <x-icon :name="$icon" class="w-6 h-6" />
                            <span class="absolute -top-1 -right-1 grid place-items-center w-5 h-5 rounded-full bg-brand-600 text-[10px] font-bold text-white">{{ $loop->iteration }}</span>
                        </span>
                        <h3 class="mt-5 font-semibold text-slate-900">{{ $title }}</h3>
                        <p class="mt-2 text-sm text-slate-600 leading-relaxed">{{ $text }}</p>
                    </li>
                @endforeach
            </ol>
        </div>
    </section>

    {{-- ── UPI QR payment features ────────────────────────────────────────── --}}
    <section id="qr" class="py-20 lg:py-28">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 grid lg:grid-cols-2 gap-16 items-center">
            <div class="order-2 lg:order-1">
                <div class="relative rounded-3xl bg-gradient-to-br from-brand-50 via-white to-emerald-50 ring-1 ring-slate-200 p-6 sm:p-10">
                    <div class="grid sm:grid-cols-2 gap-4">
                        <div class="rounded-2xl bg-white ring-1 ring-slate-200 shadow-card p-5">
                            <div class="text-xs font-semibold text-slate-500">Desktop checkout</div>
                            <div class="mt-3 flex items-center gap-3">
                                <x-icon name="qr" class="w-10 h-10 text-slate-900" />
                                <div class="text-sm text-slate-700">Scan the QR with any UPI app</div>
                            </div>
                        </div>
                        <div class="rounded-2xl bg-white ring-1 ring-slate-200 shadow-card p-5">
                            <div class="text-xs font-semibold text-slate-500">Mobile checkout</div>
                            <div class="mt-3 flex items-center gap-3">
                                <x-icon name="phone" class="w-10 h-10 text-slate-900" />
                                <div class="text-sm text-slate-700">Tap to open the UPI app directly</div>
                            </div>
                        </div>
                        <div class="sm:col-span-2 rounded-2xl bg-slate-950 text-slate-300 p-5 font-mono text-[12px] leading-relaxed overflow-x-auto">
                            <div class="text-slate-500"># Generated per order</div>
                            <div>upi://pay?<span class="text-sky-300">pa</span>=yourstore@bank&amp;<span class="text-sky-300">pn</span>=Your%20Store</div>
                            <div class="pl-4">&amp;<span class="text-sky-300">am</span>=<span class="text-emerald-300">1499.00</span>&amp;<span class="text-sky-300">cu</span>=INR&amp;<span class="text-sky-300">tr</span>=<span class="text-amber-300">ORD7K2M9XQ4B8N1L</span></div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="order-1 lg:order-2">
                <div class="text-sm font-semibold text-brand-600">UPI QR payments</div>
                <h2 class="mt-2 text-3xl sm:text-4xl font-bold tracking-tight text-slate-900">A unique, pre-filled QR for every order</h2>
                <p class="mt-4 text-lg text-slate-600 leading-relaxed">Customers never type an amount or a UPI ID. Each order carries its own reference, so payments can be matched to the right order.</p>
                <ul class="mt-8 grid sm:grid-cols-2 gap-x-6 gap-y-4 text-sm">
                    @foreach ([
                        'Dynamic QR rendered as SVG per order',
                        'Exact amount and unique transaction reference',
                        'UPI app deep links on mobile devices',
                        'Configurable order expiry with live countdown',
                        'Multiple UPI accounts with rotation and daily limits',
                        'Shareable payment links from the dashboard',
                        'Optional return to your site via allowed redirect domains',
                        'Works with GPay, PhonePe, Paytm, BHIM and other UPI apps',
                    ] as $point)
                        <li class="flex gap-2.5 text-slate-700"><x-icon name="check-circle" class="w-5 h-5 text-emerald-500 shrink-0" />{{ $point }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    {{-- ── Automated payment detection ────────────────────────────────────── --}}
    <section id="verification" class="bg-slate-950 text-white py-20 lg:py-28 relative overflow-hidden">
        <div class="py-hero-mesh absolute inset-0 opacity-60"></div>
        <div class="relative mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="grid lg:grid-cols-12 gap-12">
                <div class="lg:col-span-5">
                    <div class="text-sm font-semibold text-emerald-300">Automated payment detection</div>
                    <h2 class="mt-2 text-3xl sm:text-4xl font-bold tracking-tight">Orders update themselves — through the provider you trust</h2>
                    <p class="mt-4 text-slate-300 leading-relaxed">While the customer is on the checkout page, and afterwards through the scheduler, {{ $appName }} checks each pending order with its provider. Only a validated provider success bound to the order marks it paid.</p>
                    <ul class="mt-8 space-y-4 text-sm text-slate-300">
                        @foreach ([
                            'Background verification for customers who close the page early',
                            'Late-payment recovery window after expiry for supported providers',
                            'Concurrency locks so one payment can never be applied twice',
                            'Every check recorded in the order’s verification history',
                        ] as $point)
                            <li class="flex gap-2.5"><x-icon name="check" class="w-5 h-5 text-emerald-300 shrink-0" />{{ $point }}</li>
                        @endforeach
                    </ul>
                </div>
                <div class="lg:col-span-7">
                    <div class="rounded-2xl bg-white/5 ring-1 ring-white/10 overflow-hidden backdrop-blur">
                        <div class="px-5 py-4 border-b border-white/10 text-sm font-semibold">Verification methods</div>
                        <div class="divide-y divide-white/10">
                            @foreach ([
                                ['Paytm Payment Gateway', 'Hosted checkout · signed status API (checksum validated)', 'Official API', 'bg-emerald-400/15 text-emerald-300 ring-emerald-400/30'],
                                ['PhonePe Payment Gateway', 'Hosted checkout · OAuth-authenticated status API', 'Official API', 'bg-emerald-400/15 text-emerald-300 ring-emerald-400/30'],
                                ['Paytm for Business', 'UPI QR · polls a merchant status endpoint without signed responses', 'Unofficial · experimental', 'bg-amber-400/15 text-amber-200 ring-amber-400/30'],
                                ['Any UPI ID', 'UPI QR · customer submits UTR, merchant confirms against their bank', 'Manual review', 'bg-sky-400/15 text-sky-200 ring-sky-400/30'],
                            ] as [$name, $desc, $badge, $badgeClass])
                                <div class="px-5 py-4 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                                    <div>
                                        <div class="font-semibold text-white">{{ $name }}</div>
                                        <div class="text-sm text-slate-400">{{ $desc }}</div>
                                    </div>
                                    <span class="self-start sm:self-auto shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset {{ $badgeClass }}">{{ $badge }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <p class="mt-4 text-xs text-slate-400 leading-relaxed">
                        Paytm for Business detection relies on an undocumented Paytm endpoint with no SLA and is not bank-verified; operators can disable it with <code class="font-mono text-slate-300">GATEWAY_ENABLE_PAYTM_BUSINESS=false</code>. For commercial volumes, use an official payment gateway integration.
                    </p>
                    <div class="mt-8 flex flex-wrap items-center gap-2 text-xs font-semibold">
                        <span class="text-slate-400 font-medium mr-1">Order states:</span>
                        @foreach ([['Pending', 'bg-amber-400/15 text-amber-200', 'awaiting payment'], ['Paid', 'bg-emerald-400/15 text-emerald-200', 'confirmed'], ['Under review', 'bg-indigo-400/20 text-indigo-200', 'UTR submitted'], ['Expired', 'bg-white/10 text-slate-300', 'window closed']] as [$state, $cls, $hint])
                            <span class="rounded-md px-2.5 py-1 {{ $cls }}" title="{{ $hint }}">{{ $state }}</span>
                        @endforeach
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- ── Merchant dashboard overview ────────────────────────────────────── --}}
    <section id="dashboard" class="py-20 lg:py-28">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="text-center max-w-2xl mx-auto">
                <div class="text-sm font-semibold text-brand-600">Merchant dashboard</div>
                <h2 class="mt-2 text-3xl sm:text-4xl font-bold tracking-tight text-slate-900">Your payments, accounts and keys in one place</h2>
                <p class="mt-4 text-lg text-slate-600">Every merchant gets an isolated workspace. Administrators get oversight across merchants with a transaction debugger and audit history.</p>
            </div>
            <div class="mt-14 rounded-2xl ring-1 ring-slate-200 shadow-pop overflow-hidden bg-white">
                <div class="flex items-center gap-2 px-4 py-3 border-b border-slate-200 bg-slate-50">
                    <span class="w-3 h-3 rounded-full bg-slate-300"></span><span class="w-3 h-3 rounded-full bg-slate-300"></span><span class="w-3 h-3 rounded-full bg-slate-300"></span>
                    <span class="ml-3 truncate rounded-md bg-white ring-1 ring-slate-200 px-3 py-0.5 text-xs text-slate-500 font-mono">{{ preg_replace('#^https?://#', '', route('dashboard')) }}</span>
                </div>
                <div class="grid md:grid-cols-12">
                    <aside class="hidden md:block md:col-span-3 border-r border-slate-200 p-4 space-y-5 text-sm">
                        <x-logo />
                        @foreach (['Payments' => [['home', 'Dashboard', true], ['receipt', 'Orders', false], ['qr', 'UPI Accounts', false]], 'Developers' => [['key', 'API & Webhooks', false], ['book', 'API Docs', false]]] as $heading => $items)
                            <div>
                                <div class="px-2 mb-1 text-[10px] font-semibold uppercase tracking-wider text-slate-400">{{ $heading }}</div>
                                @foreach ($items as [$icon, $label, $active])
                                    <div @class(['flex items-center gap-2.5 rounded-lg px-2 py-1.5', 'bg-brand-50 text-brand-700 font-medium' => $active, 'text-slate-600' => ! $active])><x-icon :name="$icon" class="w-4 h-4" />{{ $label }}</div>
                                @endforeach
                            </div>
                        @endforeach
                    </aside>
                    <div class="md:col-span-9 p-5 sm:p-7 bg-slate-50/50">
                        <div class="flex items-center justify-between">
                            <div class="text-lg font-bold text-slate-900">Dashboard</div>
                            <span class="btn btn-primary btn-sm pointer-events-none"><x-icon name="plus" class="w-4 h-4" /> New payment link</span>
                        </div>
                        <div class="mt-5 grid grid-cols-2 lg:grid-cols-4 gap-3">
                            @foreach ([['Collected today', '₹—', 'banknotes'], ['Paid orders', '—', 'check-circle'], ['Pending', '—', 'clock'], ['Needs review', '—', 'eye']] as [$label, $val, $icon])
                                <div class="rounded-xl bg-white ring-1 ring-slate-200 p-4">
                                    <div class="flex items-center justify-between text-xs text-slate-500">{{ $label }}<x-icon :name="$icon" class="w-4 h-4 text-slate-400" /></div>
                                    <div class="mt-2 text-xl font-bold text-slate-300 tabular-nums">{{ $val }}</div>
                                </div>
                            @endforeach
                        </div>
                        <div class="mt-4 rounded-xl bg-white ring-1 ring-slate-200 overflow-hidden">
                            <div class="px-4 py-3 border-b border-slate-100 text-sm font-semibold text-slate-900">Recent orders</div>
                            @foreach ([['ORD…Q4B8', 'Paid', 'bg-emerald-50 text-emerald-700 ring-emerald-600/20'], ['ORD…M2C7', 'Pending', 'bg-amber-50 text-amber-700 ring-amber-600/20'], ['ORD…X9D1', 'Under review', 'bg-sky-50 text-sky-700 ring-sky-600/20']] as [$id, $status, $cls])
                                <div class="px-4 py-3 flex items-center justify-between text-sm border-b border-slate-100 last:border-0">
                                    <span class="font-mono text-slate-600">{{ $id }}</span>
                                    <span class="hidden sm:block h-2 w-24 rounded-full bg-slate-100"></span>
                                    <span class="rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset {{ $cls }}">{{ $status }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </div>
            <div class="mt-12 grid sm:grid-cols-2 lg:grid-cols-4 gap-6">
                @foreach ([
                    ['receipt', 'Orders & reports', 'Search, filter and inspect every order with its verification and webhook history.'],
                    ['qr', 'UPI accounts', 'Add accounts, set a default, enable rotation and per-account daily limits.'],
                    ['eye', 'UTR review', 'Approve or reject customer-submitted UTRs after checking your bank statement.'],
                    ['users', 'Admin controls', 'Manage merchants, review all orders and trace transactions in the debugger.'],
                ] as [$icon, $title, $text])
                    <div>
                        <x-icon :name="$icon" class="w-6 h-6 text-brand-600" />
                        <h3 class="mt-3 font-semibold text-slate-900">{{ $title }}</h3>
                        <p class="mt-1.5 text-sm text-slate-600 leading-relaxed">{{ $text }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- ── Developer API ──────────────────────────────────────────────────── --}}
    <section id="developers" class="bg-slate-50 border-y border-slate-200/70 py-20 lg:py-28">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 grid lg:grid-cols-2 gap-14 items-start">
            <div>
                <div class="text-sm font-semibold text-brand-600">Developer API</div>
                <h2 class="mt-2 text-3xl sm:text-4xl font-bold tracking-tight text-slate-900">A small, predictable REST API</h2>
                <p class="mt-4 text-lg text-slate-600 leading-relaxed">Authenticate with an API key and secret, create orders, read their status and receive webhooks. That's the whole integration.</p>
                <dl class="mt-10 grid sm:grid-cols-2 gap-6">
                    @foreach ([
                        ['key', 'Key + secret auth', 'Separate Live and Sandbox credentials, rotatable from the dashboard.'],
                        ['shield', 'Signed webhooks', 'HMAC-SHA256 over timestamp and raw body, with a 5-minute tolerance.'],
                        ['refresh', 'Idempotent events', 'Event IDs and sequence numbers for safe, ordered processing.'],
                        ['bolt', 'Rate limited', 'Per-key, per-IP and failed-auth limits with Retry-After headers.'],
                    ] as [$icon, $title, $text])
                        <div class="flex gap-3">
                            <span class="grid place-items-center w-9 h-9 rounded-lg bg-white ring-1 ring-slate-200 text-brand-600 shrink-0"><x-icon :name="$icon" class="w-5 h-5" /></span>
                            <div><dt class="font-semibold text-slate-900">{{ $title }}</dt><dd class="mt-1 text-sm text-slate-600">{{ $text }}</dd></div>
                        </div>
                    @endforeach
                </dl>
                <div class="mt-10 overflow-hidden rounded-xl ring-1 ring-slate-200 bg-white">
                    <table class="min-w-full text-sm">
                        <tbody class="divide-y divide-slate-100">
                            @foreach ([['POST', $apiPath.'/orders', 'Create a payment order'], ['GET', $apiPath.'/orders/{id}', 'Retrieve order status'], ['GET', $apiPath.'/accounts', 'List your UPI accounts']] as [$m, $path, $desc])
                                <tr>
                                    <td class="px-4 py-3 w-16"><span @class(['rounded px-1.5 py-0.5 font-mono text-[11px] font-bold', 'bg-emerald-50 text-emerald-700' => $m === 'POST', 'bg-sky-50 text-sky-700' => $m === 'GET'])>{{ $m }}</span></td>
                                    <td class="px-4 py-3 font-mono text-[13px] text-slate-800">{{ $path }}</td>
                                    <td class="px-4 py-3 text-slate-500 hidden sm:table-cell">{{ $desc }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="lg:sticky lg:top-24 rounded-2xl bg-slate-950 shadow-pop ring-1 ring-slate-800 overflow-hidden">
                <div class="flex items-center gap-1 px-3 py-2.5 border-b border-slate-800" role="tablist" aria-label="Code examples">
                    @foreach (['create' => 'Create order', 'webhook' => 'Verify webhook', 'status' => 'Get status'] as $key => $label)
                        <button type="button" role="tab" id="tab-{{ $key }}" aria-controls="panel-{{ $key }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}" class="py-tab rounded-md px-3 py-1.5 text-xs font-semibold text-slate-400 hover:text-white">{{ $label }}</button>
                    @endforeach
                </div>
<pre id="panel-create" role="tabpanel" aria-labelledby="tab-create" class="p-5 text-[13px] leading-relaxed font-mono text-slate-300 overflow-x-auto"><span class="text-slate-500"># Create a UPI payment order</span>
<span class="text-sky-400">curl</span> -X POST {{ $apiBase }}/orders \
  -H <span class="text-emerald-300">"X-Api-Key: key_xxx"</span> \
  -H <span class="text-emerald-300">"X-Api-Secret: sec_xxx"</span> \
  -H <span class="text-emerald-300">"Content-Type: application/json"</span> \
  -d <span class="text-amber-300">'{"amount": 1499, "client_order_id": "INV1001"}'</span>

<span class="text-slate-500"># 201 Created</span>
{
  <span class="text-sky-300">"success"</span>: true,
  <span class="text-sky-300">"data"</span>: {
    <span class="text-sky-300">"order_id"</span>: <span class="text-emerald-300">"ORD7K2M9XQ4B8N1L"</span>,
    <span class="text-sky-300">"amount"</span>: <span class="text-emerald-300">"1499.00"</span>,
    <span class="text-sky-300">"status"</span>: <span class="text-emerald-300">"pending"</span>,
    <span class="text-sky-300">"payment_url"</span>: <span class="text-emerald-300">"{{ $checkoutBase }}/ORD7K2…"</span>
  }
}</pre>
<pre id="panel-webhook" role="tabpanel" aria-labelledby="tab-webhook" hidden class="p-5 text-[13px] leading-relaxed font-mono text-slate-300 overflow-x-auto"><span class="text-slate-500">// PHP — verify X-Signature: t=&lt;ts&gt;,v1=&lt;hmac&gt;</span>
$body   = file_get_contents(<span class="text-emerald-300">'php://input'</span>);
$header = $_SERVER[<span class="text-emerald-300">'HTTP_X_SIGNATURE'</span>] ?? <span class="text-emerald-300">''</span>;

<span class="text-sky-400">if</span> (!preg_match(<span class="text-emerald-300">'/^t=(\d+),v1=([a-f0-9]{64})$/'</span>, $header, $m)
    || abs(time() - (int) $m[1]) &gt; 300
    || !hash_equals(
        hash_hmac(<span class="text-emerald-300">'sha256'</span>, $m[1].<span class="text-emerald-300">'.'</span>.$body, $secret),
        $m[2])) {
    http_response_code(401); exit;
}

$event = json_decode($body, true);
<span class="text-slate-500">// Deduplicate on $event['event_id'], then handle
// $event['event'] === 'order.paid'</span></pre>
<pre id="panel-status" role="tabpanel" aria-labelledby="tab-status" hidden class="p-5 text-[13px] leading-relaxed font-mono text-slate-300 overflow-x-auto"><span class="text-slate-500"># Retrieve an order</span>
<span class="text-sky-400">curl</span> {{ $apiBase }}/orders/ORD7K2M9XQ4B8N1L \
  -H <span class="text-emerald-300">"X-Api-Key: key_xxx"</span> \
  -H <span class="text-emerald-300">"X-Api-Secret: sec_xxx"</span>

<span class="text-slate-500"># status: pending | paid | expired | review</span>
{
  <span class="text-sky-300">"data"</span>: {
    <span class="text-sky-300">"order_id"</span>: <span class="text-emerald-300">"ORD7K2M9XQ4B8N1L"</span>,
    <span class="text-sky-300">"status"</span>: <span class="text-emerald-300">"paid"</span>,
    <span class="text-sky-300">"utr"</span>: <span class="text-emerald-300">"4xxxxxxxxx21"</span>
  }
}</pre>
                <div class="border-t border-slate-800 px-5 py-3 flex items-center justify-between text-xs">
                    <span class="text-slate-500">Sandbox keys start with <span class="font-mono text-slate-300">test_key_</span></span>
                    <a href="{{ route('docs') }}" class="font-semibold text-emerald-300 hover:text-emerald-200 inline-flex items-center gap-1">Full API docs <x-icon name="arrow-right" class="w-3.5 h-3.5" /></a>
                </div>
            </div>
        </div>
    </section>

    {{-- ── Integration information ────────────────────────────────────────── --}}
    <section id="integration" class="py-20 lg:py-28">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <div class="max-w-2xl">
                <div class="text-sm font-semibold text-brand-600">Integration</div>
                <h2 class="mt-2 text-3xl sm:text-4xl font-bold tracking-tight text-slate-900">Built to fit into your existing stack</h2>
                <p class="mt-4 text-lg text-slate-600">Any backend that can make an HTTPS request and receive a webhook can integrate {{ $appName }}.</p>
            </div>
            <div class="mt-12 grid md:grid-cols-3 gap-6">
                <div class="rounded-2xl ring-1 ring-slate-200 p-7">
                    <h3 class="font-semibold text-slate-900 flex items-center gap-2"><x-icon name="sparkles" class="w-5 h-5 text-brand-600" /> Test in Sandbox first</h3>
                    <p class="mt-3 text-sm text-slate-600 leading-relaxed">Sandbox keys create clearly marked TEST orders with a simulated checkout, so you can exercise paid, failed, pending and timeout webhooks. Sandbox orders never represent real money and are isolated from Live data and totals.</p>
                </div>
                <div class="rounded-2xl ring-1 ring-slate-200 p-7">
                    <h3 class="font-semibold text-slate-900 flex items-center gap-2"><x-icon name="link" class="w-5 h-5 text-brand-600" /> Webhook events</h3>
                    <div class="mt-4 flex flex-wrap gap-2">
                        @foreach (['order.paid', 'order.expired', 'order.under_review', 'order.failed', 'order.pending', 'order.timeout'] as $event)
                            <span class="rounded-md bg-slate-100 px-2 py-1 font-mono text-xs text-slate-700">{{ $event }}</span>
                        @endforeach
                    </div>
                    <p class="mt-3 text-xs text-slate-500">Failed, pending and timeout events are Sandbox simulations. Delivery is at-least-once with retries.</p>
                </div>
                <div class="rounded-2xl ring-1 ring-slate-200 p-7">
                    <h3 class="font-semibold text-slate-900 flex items-center gap-2"><x-icon name="building" class="w-5 h-5 text-brand-600" /> Self-hosted</h3>
                    <p class="mt-3 text-sm text-slate-600 leading-relaxed">Runs on your own Laravel 12, PHP 8.2+ and MySQL server — a VPS with Nginx or shared hosting with cPanel — with a queue worker and scheduler for verification and webhooks.</p>
                </div>
            </div>

            <div id="get-started" class="mt-16 rounded-3xl bg-gradient-to-br from-brand-700 via-indigo-800 to-teal-800 text-white p-8 sm:p-12 relative overflow-hidden">
                <div class="py-grid absolute inset-0 opacity-50"></div>
                <div class="relative grid lg:grid-cols-2 gap-10 items-center">
                    <div>
                        <h2 class="text-3xl sm:text-4xl font-bold tracking-tight">Ready to accept UPI payments?</h2>
                        <p class="mt-4 text-indigo-100 leading-relaxed">
                            @if ($canRegister)
                                Create your merchant account, add a UPI account, and make your first Sandbox order in minutes.
                            @else
                                Merchant accounts are created by the {{ $appName }} administrator. Once you have access, sign in, add a UPI account and make your first Sandbox order.
                            @endif
                        </p>
                        <div class="mt-8 flex flex-wrap gap-3">
                            @if ($canRegister)
                                <a href="{{ route('register') }}" class="btn btn-lg bg-white text-slate-900 hover:bg-slate-100">Create merchant account <x-icon name="arrow-right" class="w-5 h-5" /></a>
                            @elseif ($supportEmail)
                                <a href="mailto:{{ $supportEmail }}?subject={{ rawurlencode('Merchant access request — '.$appName) }}" class="btn btn-lg bg-white text-slate-900 hover:bg-slate-100">Request merchant access <x-icon name="arrow-right" class="w-5 h-5" /></a>
                            @endif
                            @guest
                                <a href="{{ route('login') }}" class="btn btn-lg bg-white/10 text-white ring-1 ring-inset ring-white/25 hover:bg-white/15">Merchant Login</a>
                            @else
                                <a href="{{ route('dashboard') }}" class="btn btn-lg bg-white/10 text-white ring-1 ring-inset ring-white/25 hover:bg-white/15">Open Dashboard</a>
                            @endguest
                            <a href="{{ route('docs') }}" class="btn btn-lg text-white hover:bg-white/10"><x-icon name="book" class="w-5 h-5" /> Read the docs</a>
                        </div>
                    </div>
                    <ol class="space-y-3 text-sm">
                        @foreach ([
                            'Sign in and open API & Webhooks to copy your Sandbox keys',
                            'Set your webhook URL and store the signing secret on your server',
                            'Create a Sandbox order and simulate a payment',
                            'Add your UPI account and switch to Live keys',
                        ] as $step)
                            <li class="flex items-start gap-3 rounded-xl bg-white/10 ring-1 ring-white/15 px-4 py-3">
                                <span class="grid place-items-center w-6 h-6 rounded-full bg-emerald-300 text-slate-950 text-xs font-bold shrink-0">{{ $loop->iteration }}</span>
                                <span class="text-indigo-50">{{ $step }}</span>
                            </li>
                        @endforeach
                    </ol>
                </div>
            </div>
        </div>
    </section>

    {{-- ── Footer ─────────────────────────────────────────────────────────── --}}
    <footer class="bg-slate-950 text-slate-400">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 py-16 grid gap-10 sm:grid-cols-2 lg:grid-cols-5">
            <div class="lg:col-span-2">
                <x-logo dark />
                <p class="mt-4 text-sm leading-relaxed max-w-sm">Self-hosted UPI payment infrastructure: dynamic QR checkout, payment verification, signed webhooks and a developer API.</p>
                <p class="mt-4 text-xs leading-relaxed max-w-sm text-slate-500">{{ $appName }} is software, not a bank or payment aggregator. Payments are made by customers directly to the merchant's own UPI account; {{ $appName }} does not hold or pool funds.</p>
            </div>
            <div>
                <div class="text-sm font-semibold text-white">Product</div>
                <ul class="mt-4 space-y-2.5 text-sm">
                    <li><a href="#product" class="hover:text-white transition-colors">Platform</a></li>
                    <li><a href="#qr" class="hover:text-white transition-colors">UPI QR checkout</a></li>
                    <li><a href="#verification" class="hover:text-white transition-colors">Payment verification</a></li>
                    <li><a href="#dashboard" class="hover:text-white transition-colors">Merchant dashboard</a></li>
                </ul>
            </div>
            <div>
                <div class="text-sm font-semibold text-white">Developers</div>
                <ul class="mt-4 space-y-2.5 text-sm">
                    <li><a href="{{ route('docs') }}" class="hover:text-white transition-colors">API documentation</a></li>
                    <li><a href="{{ route('docs') }}#webhooks" class="hover:text-white transition-colors">Webhooks</a></li>
                    <li><a href="#integration" class="hover:text-white transition-colors">Integration guide</a></li>
                </ul>
            </div>
            <div>
                <div class="text-sm font-semibold text-white">Account</div>
                <ul class="mt-4 space-y-2.5 text-sm">
                    @auth
                        <li><a href="{{ route('dashboard') }}" class="hover:text-white transition-colors">Dashboard</a></li>
                    @else
                        <li><a href="{{ route('login') }}" class="hover:text-white transition-colors">Merchant Login</a></li>
                        @if ($canRegister)<li><a href="{{ route('register') }}" class="hover:text-white transition-colors">Create account</a></li>@endif
                    @endauth
                    @if ($supportEmail)<li><a href="mailto:{{ $supportEmail }}" class="hover:text-white transition-colors">Contact</a></li>@endif
                </ul>
            </div>
        </div>
        <div class="border-t border-slate-800">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 py-6 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs text-slate-500">
                <span>© {{ date('Y') }} {{ $appName }}. All rights reserved.</span>
                <span>UPI is a product of NPCI. App names are trademarks of their respective owners.</span>
            </div>
        </div>
    </footer>
</div>

<script nonce="{{ $csp_nonce }}">
(() => {
    const header = document.getElementById('py-header');
    const menu = document.getElementById('py-mobile-menu');
    const btn = document.getElementById('py-menu-btn');
    const setSolid = () => {
        const solid = window.scrollY > 24 || !menu.classList.contains('hidden');
        header.classList.toggle('bg-white/95', solid);
        header.classList.toggle('backdrop-blur', solid);
        header.classList.toggle('shadow-sm', solid);
        header.querySelectorAll('.py-nav-link').forEach(a => {
            a.classList.toggle('text-slate-300', !solid); a.classList.toggle('hover:text-white', !solid);
            a.classList.toggle('text-slate-600', solid); a.classList.toggle('hover:text-slate-900', solid);
        });
        header.querySelector('.py-logo-dark').classList.toggle('hidden', solid); header.querySelector('.py-logo-dark').classList.toggle('block', !solid);
        header.querySelector('.py-logo-light').classList.toggle('hidden', !solid); header.querySelector('.py-logo-light').classList.toggle('block', solid);
        const login = header.querySelector('.py-login');
        if (login) {
            login.classList.toggle('text-slate-200', !solid); login.classList.toggle('ring-white/20', !solid); login.classList.toggle('hover:bg-white/10', !solid);
            login.classList.toggle('text-slate-700', solid); login.classList.toggle('ring-slate-300', solid); login.classList.toggle('hover:bg-slate-50', solid);
        }
        btn.classList.toggle('text-white', !solid); btn.classList.toggle('hover:bg-white/10', !solid);
        btn.classList.toggle('text-slate-700', solid); btn.classList.toggle('hover:bg-slate-100', solid);
    };
    btn.addEventListener('click', () => {
        const open = menu.classList.toggle('hidden') === false;
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        setSolid();
    });
    menu.querySelectorAll('[data-close-menu]').forEach(a => a.addEventListener('click', () => { menu.classList.add('hidden'); btn.setAttribute('aria-expanded', 'false'); setSolid(); }));
    window.addEventListener('scroll', setSolid, { passive: true });
    setSolid();

    const tabs = document.querySelectorAll('[role="tab"]');
    tabs.forEach(tab => tab.addEventListener('click', () => {
        tabs.forEach(t => {
            const selected = t === tab;
            t.setAttribute('aria-selected', selected ? 'true' : 'false');
            document.getElementById(t.getAttribute('aria-controls')).hidden = !selected;
        });
    }));
})();
</script>
@endsection
