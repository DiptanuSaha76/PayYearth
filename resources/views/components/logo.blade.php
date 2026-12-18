@props(['dark' => false])
@php $gradientId = 'py-mark-'.\Illuminate\Support\Str::random(8); @endphp
{{-- PayYearth logo: gradient "P" mark with an orbiting "earth" dot + wordmark. --}}
<span {{ $attributes->merge(['class' => 'inline-flex items-center gap-2.5']) }}>
    <svg viewBox="0 0 32 32" class="w-8 h-8 shrink-0 drop-shadow-sm" aria-hidden="true">
        <defs>
            <linearGradient id="{{ $gradientId }}" x1="0" y1="0" x2="32" y2="32" gradientUnits="userSpaceOnUse">
                <stop stop-color="#6366f1"/><stop offset=".55" stop-color="#4338ca"/><stop offset="1" stop-color="#0f766e"/>
            </linearGradient>
        </defs>
        <rect width="32" height="32" rx="8" fill="url(#{{ $gradientId }})"/>
        <path d="M10.5 25V7.5h6.25a6.25 6.25 0 0 1 0 12.5H10.5" fill="none" stroke="#fff" stroke-width="3.4" stroke-linecap="round" stroke-linejoin="round"/>
        <circle cx="23.6" cy="23.4" r="2.6" fill="#6ee7b7"/>
    </svg>
    @php $name = config('app.name', 'PayYearth'); @endphp
    @if ($name === 'PayYearth')
        <span class="font-extrabold tracking-tight text-[17px] {{ $dark ? 'text-white' : 'text-slate-900' }}">Pay<span class="{{ $dark ? 'text-emerald-300' : 'text-brand-700' }}">Yearth</span></span>
    @else
        <span class="font-bold tracking-tight text-[17px] {{ $dark ? 'text-white' : 'text-slate-900' }}">{{ $name }}</span>
    @endif
</span>
