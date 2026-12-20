{{-- Settings → Sign-in details, step 2: the code sent to the new email or mobile (AccountContactController). --}}
@php
    use Iquesters\Foundation\Enums\Module;
    use Iquesters\Foundation\Support\ConfProvider;

    $layout = class_exists(\Iquesters\UserInterface\UserInterfaceServiceProvider::class)
        ? ConfProvider::from(Module::USER_INFE)->app_layout
        : ConfProvider::from(Module::USER_MGMT)->app_layout;
    $what = $pending['type'] === 'email' ? 'email address' : 'mobile number';
@endphp

@extends($layout)

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Confirm your '.$what]))

@section('content')
<div class="row justify-content-center">
    <div class="col-12 col-md-8 col-lg-6">
        <h1 class="h6 fw-semibold mb-1">Confirm your {{ $what }}</h1>
        <p class="text-muted small mb-3">
            @if (! empty($pending['recheck']))
                First, to check it's you: enter the code we sent to <strong>{{ $pending['masked'] }}</strong>{{ $pending['channel'] === 'whatsapp' ? ' on WhatsApp' : '' }}. Then we send one to the new address.
            @else
                Enter the code we sent to <strong>{{ $pending['masked'] }}</strong>{{ $pending['channel'] === 'whatsapp' ? ' on WhatsApp' : '' }}.
            @endif
        </p>

        @include('userinterface::components.form', ['id' => 'account-contact-verify', 'form_mode' => 'edit'])

        <p class="small mt-3 mb-0"><a href="{{ route('settings.contact.cancel') }}">Use a different {{ $what }}</a></p>
    </div>
</div>
@endsection
