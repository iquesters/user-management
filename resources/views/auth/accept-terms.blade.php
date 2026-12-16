@extends(app('auth.layout'))

@section('auth-card-class', 'col-md-7 col-lg-4')

@section('content')
<div class="w-100">
    <h1 class="h6 mb-2">{{ __('Before you continue') }}</h1>
    <p class="small text-muted mb-3">
        {{ __('Please read and agree to the Terms and conditions and the Privacy policy. We ask again only when they change.') }}
    </p>

    {{-- Form 1 (accept-terms): the Terms tick box + "Agree and continue". --}}
    @include('userinterface::components.form', ['id' => $formId])

    {{-- Form 2 (logout-form): only a "Sign out" button, no fields. Signing out needs no agreement. --}}
    <div class="mt-3">
        @include('userinterface::components.form', ['id' => 'logout-form'])
    </div>
</div>
@endsection
