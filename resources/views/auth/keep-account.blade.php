{{-- What an account waiting to be deleted sees instead of every page (EnsureAccountKept), like Wiimo's. --}}
@extends(app('auth.layout'))

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Keep your account?']))
@section('auth-card-class', 'col-md-7 col-lg-4')

@section('content')
<div class="w-100 text-center">
    <div class="mb-3">
        <span class="d-inline-flex align-items-center justify-content-center rounded-circle bg-warning-subtle text-warning-emphasis" style="width:56px;height:56px;">
            <i class="fas fa-exclamation-triangle fa-lg" aria-hidden="true"></i>
        </span>
    </div>
    <h1 class="h6 mb-2">{{ __('Your account is scheduled for deletion') }}</h1>
    <p class="small text-muted mb-3">
        @if ($deleteAfter)
            Your account will be deleted for good on <strong>{!! \Iquesters\Foundation\Support\LocalTime::html($deleteAfter, 'date') !!}</strong>. Do you want to keep it?
        @else
            {{ __('Your account will be deleted for good soon. Do you want to keep it?') }}
        @endif
    </p>

    {{-- Form 1 (account-keep): the Terms tick box + "Keep my account". --}}
    <div class="text-start">
        @include('userinterface::components.form', ['id' => $formId])
    </div>

    {{-- Form 2 (logout-form): only a "Sign out" button. Signing out lets the deletion go ahead. --}}
    <div class="mt-3">
        @include('userinterface::components.form', ['id' => 'logout-form'])
    </div>
    <p class="small text-muted mt-2 mb-0">{{ __('If you sign out, the deletion goes ahead on the date above.') }}</p>
</div>
@endsection
