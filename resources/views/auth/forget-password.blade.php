@extends(app('auth.layout'))

@php
    // auth_form_type conf: schema (default) | classic | both (classic and both are deprecated)
    $showClassic = \Iquesters\UserManagement\Support\AuthFormSchema::showsClassic();
    $showSchema = \Iquesters\UserManagement\Support\AuthFormSchema::showsSchema();
    $formCol = $showClassic && $showSchema ? 'col-6' : 'col-12';
@endphp
@unless ($showClassic && $showSchema)
    @section('auth-card-class', 'col-md-7 col-lg-4')
@endunless

@section('content')
@php
    use Iquesters\Foundation\Enums\Module;
    use Iquesters\Foundation\Support\ConfProvider;

    // The schema form fetches a v3 token for 'password_reset_link' (PasswordResetLinkController).
    $recaptchaEnabled = ConfProvider::from(Module::USER_MGMT)->recaptcha->enabled ?? false;
@endphp
<div class="w-100 row">
    {{-- @deprecated since 2.7: the hand-written form (auth_form_type classic/both). Removed in 3.0; the form schema replaces it. --}}
    @if ($showClassic)
    <div class="{{ $formCol }}">
        <div class="mb-4 text-muted">
            {{ __('Forgot your password? No problem. Just let us know your email address and we will email you a password reset link that will allow you to choose a new one.') }}
        </div>

        <form method="POST" action="{{ route('password.email') }}" id="passwordEmailForm" data-recaptcha-action="password_reset_link">
            @csrf

            <!-- Email Address -->
            <div class="mb-3">
                <label for="email" class="form-label">{{ __('Email') }}</label>
                <input id="email" class="form-control" type="email" name="email" value="{{ old('email') }}" required autofocus>
                @if ($errors->has('email'))
                <div class="text-danger mt-2">
                    {{ $errors->first('email') }}
                </div>
                @endif
            </div>

            @include('usermanagement::components.recaptcha-field')

            <div class="d-flex justify-content-end">
                <button type="submit" class="btn btn-sm btn-outline-info" id="submitButton">
                    {{ __('Email Password Reset Link') }}
                </button>
            </div>
        </form>
    </div>
    @endif
    @if ($showSchema)
    <div class="{{ $formCol }}">
        @include('userinterface::components.form',
        [
            'id' => 'password_reset_link-form',
            'recaptchaAction' => $recaptchaEnabled ? 'password_reset_link' : null,
        ])
    </div>
    @endif
</div>

@endsection