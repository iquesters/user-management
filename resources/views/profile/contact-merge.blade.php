{{-- Settings → Sign-in details, step 3: the email or mobile belongs to another account: combine them? (AccountContactController) --}}
@php
    use Iquesters\Foundation\Enums\Module;
    use Iquesters\Foundation\Support\ConfProvider;

    $layout = class_exists(\Iquesters\UserInterface\UserInterfaceServiceProvider::class)
        ? ConfProvider::from(Module::USER_INFE)->app_layout
        : ConfProvider::from(Module::USER_MGMT)->app_layout;
    $other = $offer['other'] ?? [];
    $refusals = $offer['refusals'] ?? [];
@endphp

@extends($layout)

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Combine your accounts?']))

@section('content')
<div class="row justify-content-center">
    <div class="col-12 col-md-8 col-lg-6">
        <h1 class="h6 fw-semibold mb-1">{{ $refusals ? 'This belongs to another account' : 'Combine your accounts?' }}</h1>
        <p class="text-muted small mb-3">{{ $offer['message'] }}</p>

        <div class="border rounded-3 p-3 mb-3 small">
            <div class="text-muted mb-1">The other account</div>
            @if (! empty($other['email']))<div><i class="fas fa-fw fa-envelope text-muted me-1"></i>{{ $other['email'] }}</div>@endif
            @if (! empty($other['phone']))<div><i class="fas fa-fw fa-mobile-alt text-muted me-1"></i>{{ $other['phone'] }}</div>@endif
            @if (! empty($other['since']))<div class="text-muted mt-1">Since {!! \Iquesters\Foundation\Support\LocalTime::html($other['since'], 'date') !!}</div>@endif
        </div>

        @if ($refusals)
            <div class="alert alert-warning small" role="alert">
                @foreach ($refusals as $refusal)<div>{{ $refusal }}</div>@endforeach
            </div>
            <a href="{{ route('settings.contact.cancel') }}" class="btn btn-sm btn-outline-secondary">Back to Settings</a>
        @else
            <ul class="small text-muted ps-3 mb-3">
                <li>Registrations, payments, memberships and roles from both accounts end up in this one.</li>
                <li>The other account is removed. You sign in to this account from now on, with either email or mobile.</li>
                <li>This cannot be undone.</li>
            </ul>
            @include('userinterface::components.form', ['id' => 'account-merge', 'form_mode' => 'edit'])
            <p class="small mt-3 mb-0"><a href="{{ route('settings.contact.cancel') }}">No, keep them separate</a></p>
        @endif
    </div>
</div>
@endsection
