@extends('layouts.app')
@section('title', 'Add merchant')
@section('subtitle', 'Give a business access to its own dashboard, UPI accounts and API credentials.')
@section('back', route('admin.merchants'))

@section('content')
<div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
    <form method="POST" action="{{ route('admin.merchants.store') }}" class="lg:col-span-2 card">
        @csrf
        <div class="card-header"><h2 class="card-title">Merchant details</h2></div>
        <div class="p-5 sm:p-6">
            <div class="grid sm:grid-cols-2 gap-x-4">
                <x-input name="name" label="Contact name" required autocomplete="off" />
                <x-input name="business_name" label="Business name" required autocomplete="off" help="Shown to customers on the checkout page." />
            </div>
            <div class="grid sm:grid-cols-2 gap-x-4">
                <x-input name="email" label="Sign-in email" type="email" required autocomplete="off" placeholder="owner@business.com" />
                <x-input name="phone" label="Mobile number" placeholder="Optional" autocomplete="off" />
            </div>
            <div class="grid sm:grid-cols-2 gap-x-4">
                <x-input name="password" label="Initial password" type="password" required autocomplete="new-password" help="At least 10 characters." />
                <x-input name="password_confirmation" label="Confirm password" type="password" required autocomplete="new-password" />
            </div>
        </div>
        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-slate-100 px-5 py-4 sm:px-6">
            <a href="{{ route('admin.merchants') }}" class="btn btn-secondary">Cancel</a>
            <button class="btn btn-primary"><x-icon name="plus" class="w-4 h-4" /> Create merchant</button>
        </div>
    </form>

    <aside class="card p-5 sm:p-6 h-fit text-sm text-slate-600 space-y-3">
        <h2 class="card-title">What happens next</h2>
        <p>The merchant gets an isolated workspace with its own Live API key and secret. Sandbox keys can be generated from <span class="font-medium text-slate-800">API &amp; Webhooks</span>.</p>
        <p>Share the email and initial password through a secure channel, and ask the merchant to change the password from <span class="font-medium text-slate-800">Settings → Password</span> after signing in.</p>
        <p>This action is recorded in the admin audit log.</p>
    </aside>
</div>
@endsection
