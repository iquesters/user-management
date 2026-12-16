@extends(app('auth.layout'))

@php
    // auth_form_type conf: schema (default) | classic | both
    $showClassic = \Iquesters\UserManagement\Support\AuthFormSchema::showsClassic();
    $showSchema = \Iquesters\UserManagement\Support\AuthFormSchema::showsSchema();
    $formCol = $showClassic && $showSchema ? 'col-6' : 'col-12';
@endphp
@unless ($showClassic && $showSchema)
    @section('auth-card-class', 'col-md-7 col-lg-4')
@endunless

@section('content')
<div class="w-100">
    <div class="mb-4 text-muted">
        {{ __('This is a secure area of the application. Please confirm your password before continuing.') }}
    </div>

    <div class="row">
        @if ($showClassic)
        {{-- @deprecated since 2.7: the hand-written form (auth_form_type classic/both). Removed in 3.0; the form schema below replaces it. --}}
        <div class="{{ $formCol }}">
            <form method="POST" action="{{ route('password.confirm') }}">
                @csrf

                <div class="mb-3">
                    <label for="password" class="form-label">{{ __('Password') }}</label>
                    <input id="password" class="form-control" type="password" name="password" required autocomplete="current-password">
                    @if ($errors->has('password'))
                    <div class="text-danger mt-2">
                        {{ $errors->first('password') }}
                    </div>
                    @endif
                </div>

                <div class="d-flex justify-content-end">
                    <button type="submit" class="btn btn-sm btn-outline-info">
                        {{ __('Confirm') }}
                    </button>
                </div>
            </form>
        </div>
        @endif
        @if ($showSchema)
        <div class="{{ $formCol }}">
            @include('userinterface::components.form', ['id' => 'password-confirm-form'])
        </div>
        @endif
    </div>
</div>
@endsection
