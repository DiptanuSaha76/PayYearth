@extends('layouts.app')
@section('title', 'Operations')
@section('subtitle', 'Live activity across every merchant on the platform.')

@section('content')
<div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4 mb-6">
    @foreach ([
        ['Collected today', '₹'.number_format($amountToday, 2), $paidToday.' paid '.\Illuminate\Support\Str::plural('order', $paidToday), route('admin.orders', ['status' => 'paid'])],
        ['Pending', number_format($pending), 'Awaiting payment', route('admin.orders', ['status' => 'pending'])],
        ['Under review', number_format($review), 'UTRs waiting for the merchant', route('admin.orders', ['status' => 'review'])],
        ['Merchants', number_format($merchants), $activeMerchants.' active', route('admin.merchants')],
    ] as [$label, $value, $hint, $url])
        <a href="{{ $url }}" class="card p-5 hover:ring-slate-300 transition">
            <div class="text-sm text-slate-500">{{ $label }}</div>
            <div class="mt-1 text-2xl font-bold tracking-tight text-slate-900 tabular-nums">{{ $value }}</div>
            <div class="mt-1 text-xs text-slate-500">{{ $hint }}</div>
        </a>
    @endforeach
</div>
<div class="card overflow-hidden">
    <div class="card-header flex items-center justify-between">
        <h2 class="card-title">Latest orders</h2>
        <a href="{{ route('admin.orders') }}" class="text-sm font-medium text-brand-600 hover:text-brand-700">All orders</a>
    </div>
    @include('orders._table', ['showMerchant' => true])
</div>
@endsection
