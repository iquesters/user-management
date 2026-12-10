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

    // The schema form fetches a v3 token for 'password_reset' (NewPasswordController).
    $recaptchaEnabled = ConfProvider::from(Module::USER_MGMT)->recaptcha->enabled ?? false;
@endphp
<div class="w-100 row">
    {{-- @deprecated since 2.7: the hand-written form (auth_form_type classic/both). Removed in 3.0; the form schema replaces it. --}}
    @if ($showClassic)
    <div class="{{ $formCol }}">
        <form method="POST" action="{{ route('password.store') }}" id="passwordResetForm" data-recaptcha-action="password_reset">
            @csrf

            <!-- Password Reset Token -->
            <input type="hidden" name="token" value="{{ $request->route('token') }}">

            <!-- Email Address -->
            <div class="mb-3">
                <label for="email" class="form-label">{{ __('Email') }}</label>
                <input id="email" class="form-control" type="email" name="email" value="{{ old('email', $request->email) }}" required readonly autofocus autocomplete="username">
                @if ($errors->has('email'))
                <div class="text-danger mt-2">
                    {{ $errors->first('email') }}
                </div>
                @endif
            </div>

            <!-- Password -->
            <div class="mb-3">
                <label for="password" class="form-label">{{ __('Password') }}</label>
                <div class="input-group">
                    <input id="password" class="form-control" type="password" name="password" required autocomplete="new-password">
                    <button class="btn btn-outline-secondary toggle-password" type="button">
                        <i class="fas fa-eye-slash"></i>
                    </button>
                </div>
                <small id="passwordHelp" class="form-text text-danger">
                    Password must be at least 8 characters and include an uppercase letter, a lowercase letter, a number, and a special character (@ $ ! % * ? &).
                </small>
                @if ($errors->has('password'))
                <div class="text-danger mt-2">
                    {{ $errors->first('password') }}
                </div>
                @endif
            </div>

            <!-- Confirm Password -->
            <div class="mb-3">
                <label for="password_confirmation" class="form-label">{{ __('Confirm Password') }}</label>
                <div class="input-group">
                    <input id="password_confirmation" class="form-control" type="password" name="password_confirmation" required autocomplete="new-password">
                    <button class="btn btn-outline-secondary toggle-password" type="button">
                        <i class="fas fa-eye-slash"></i>
                    </button>
                </div>
                <div id="passwordMatch" class="text-danger small"></div>
                @if ($errors->has('password_confirmation'))
                <div class="text-danger mt-2">
                    {{ $errors->first('password_confirmation') }}
                </div>
                @endif
            </div>

            @include('usermanagement::components.recaptcha-field')

            <div class="d-flex justify-content-end">
                <button type="submit" class="btn btn-sm btn-outline-info" id="submitButton">
                    {{ __('Reset Password') }}
                </button>
            </div>
        </form>
    </div>
    @endif
    @if ($showSchema)
    <div class="{{ $formCol }}">
        @include('userinterface::components.form',
        [
            'id' => 'password_reset-form',
            'formData' => json_encode([
                'token' => $request->route('token'),
                'email' => $request->email,
            ]),
            'recaptchaAction' => $recaptchaEnabled ? 'password_reset' : null,
        ])
    </div>
    @endif
</div>

{{-- @deprecated since 2.7: the hand-written form (auth_form_type classic/both). Removed in 3.0; the form schema replaces it. --}}
@if ($showClassic)
<script>
document.addEventListener('DOMContentLoaded', function() {
    const passwordInput = document.getElementById('password');
    const confirmPasswordInput = document.getElementById('password_confirmation');
    const passwordHelp = document.getElementById('passwordHelp');
    const passwordMatch = document.getElementById('passwordMatch');
    const submitButton = document.getElementById('submitButton');

    function validatePassword() {
        const password = passwordInput.value;
        const isValid = /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[@$!%*?&])[A-Za-z\d@$!%*?&]{8,}$/.test(password);
        passwordHelp.style.display = password.length > 0 && !isValid ? 'block' : 'none';
        return isValid;
    }

    function checkPasswordMatch() {
        const match = passwordInput.value === confirmPasswordInput.value;
        passwordMatch.textContent = match ? '' : 'Passwords do not match';
        return match;
    }

    function validateForm() {
        submitButton.disabled = !(validatePassword() && checkPasswordMatch());
    }

    passwordInput.addEventListener('input', validateForm);
    confirmPasswordInput.addEventListener('input', validateForm);
    validateForm();
});
</script>
@endif

@endsection