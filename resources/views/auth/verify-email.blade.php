@extends(app('auth.layout'))

@php
    // auth_form_type conf: schema (default) | classic | both
    $showClassic = \Iquesters\UserManagement\Support\AuthFormSchema::showsClassic();
    $showSchema = \Iquesters\UserManagement\Support\AuthFormSchema::showsSchema();
@endphp

@section('content')
<div class="w-100">
    <div class="mb-4 text-muted">
        {{ __('Thanks for signing up! Before getting started, could you verify your email address by clicking on the link we just emailed to you? If you didn\'t receive the email, we will gladly send you another.') }}
    </div>

    @if (session('status') == 'verification-link-sent')
        <div class="alert alert-success">
            {{ __('A new verification link has been sent to the email address you provided during registration.') }}
        </div>
    @endif

    @if ($showClassic)
    {{-- @deprecated since 2.7: the hand-written forms (auth_form_type classic/both). Removed in 3.0; the form schemas below replace them. --}}
    <div class="d-flex align-items-center justify-content-between mt-4">
        <form method="POST" action="{{ route('verification.send') }}">
            @csrf
            <button type="submit" class="btn btn-sm btn-outline-info">
                {{ __('Resend Verification Email') }}
            </button>
        </form>

        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="btn btn-sm btn-link text-muted">
                {{ __('Log Out') }}
            </button>
        </form>
    </div>
    @endif

    @if ($showSchema)
    {{-- The resend form answers with a message and stays on this page; sign out goes home. --}}
    <div class="mt-4">
        @include('userinterface::components.form', ['id' => 'verification-send-form'])
    </div>
    <div class="mt-3">
        @include('userinterface::components.form', ['id' => 'logout-form'])
    </div>
    @endif
</div>
@endsection
