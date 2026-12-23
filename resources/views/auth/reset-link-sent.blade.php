{{-- After "Forgot password": the link is on its way (PasswordResetLinkController::sent). --}}
@extends(app('auth.layout'))

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Check your email']))
@section('auth-card-class', 'col-md-7 col-lg-4')

@section('content')
<div class="w-100 text-center">
    <div class="mb-3">
        <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-primary-subtle text-primary-emphasis" style="width:56px;height:56px;">
            <i class="fas fa-envelope fa-lg" aria-hidden="true"></i>
        </span>
    </div>
    <h1 class="h6 mb-2">{{ __('Check your email') }}</h1>
    <p class="small text-muted mb-2">
        @if ($email)
            {{ __('We have sent a link to set a new password to') }} <strong class="text-break">{{ $email }}</strong>.
        @else
            {{ __('We have sent you a link to set a new password.') }}
        @endif
    </p>
    <p class="small text-muted mb-3">{{ __("Didn't get it? Wait a minute, and look in your spam folder too.") }}</p>
    <div class="d-flex flex-wrap justify-content-center gap-2">
        <a href="{{ route('login') }}" class="btn btn-sm btn-primary">{{ __('Back to sign in') }}</a>
        <a href="{{ route('password.request') }}" class="btn btn-sm btn-outline-secondary">{{ __('Send it again') }}</a>
    </div>
</div>
@endsection
