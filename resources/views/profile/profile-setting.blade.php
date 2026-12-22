@php
    use Iquesters\Foundation\Enums\Module;
    use Iquesters\Foundation\Support\ConfProvider;

    $layout = class_exists(\Iquesters\UserInterface\UserInterfaceServiceProvider::class)
        ? ConfProvider::from(Module::USER_INFE)->app_layout
        : ConfProvider::from(Module::USER_MGMT)->app_layout;

    $sections = ['basic', 'contact', 'password', 'delete'];
    $active = in_array(request('tab'), $sections, true) ? request('tab') : 'basic';

    // Each section is a form schema (seeded by UserManagementSeeder).
    $panes = [
        'basic' => [
            'icon' => 'fas fa-fw fa-user',
            'label' => 'Basic information',
            'title' => 'Basic information',
            'text' => 'Your name and how the app looks for you.',
            'form' => 'user-profile',
            'data' => $profileData,
        ],
        // Like Wiimo: a new email or mobile is proved with a code first; another account's
        // can be merged into this one (AccountContactController, Support\AccountMerge).
        'contact' => [
            'icon' => 'fas fa-fw fa-at',
            'label' => 'Sign-in details',
            'title' => 'Sign-in details',
            'text' => 'The email and mobile you sign in with. To add or change one, we send a code to it first.',
            'current' => array_values(array_filter([
                $signIn['email'] ? ['icon' => 'fas fa-fw fa-envelope', 'value' => $signIn['email'], 'verified' => $signIn['email_verified'], 'note' => $signIn['google'] ? 'Google sign-in' : null] : null,
                $signIn['phone'] ? ['icon' => 'fas fa-fw fa-mobile-alt', 'value' => $signIn['phone'], 'verified' => $signIn['phone_verified'], 'note' => null] : null,
            ])),
            'form' => 'account-contact',
            'data' => [],
        ],
        'password' => [
            'icon' => 'fas fa-fw fa-lock',
            'label' => $hasPassword ? 'Password' : 'Set a password',
            'title' => $hasPassword ? 'Password' : 'Set a password',
            'text' => $hasPassword
                ? 'Use a long, random password to keep your account secure.'
                : 'You signed up without a password. Set one to also sign in with your email and password.',
            'form' => $hasPassword ? 'user-password-update' : 'user-password-set',
            'data' => [],
        ],
        // Your data & account: Download my data, then Delete account. The key stays "delete": the
        // app stores, emails and older links open ?tab=delete.
        'delete' => [
            'icon' => 'fas fa-fw fa-user-shield',
            'label' => 'Your data & account',
            'title' => 'Your data & account',
            'text' => 'Download your data or delete your account.',
            'download' => route('api.user-management.v1.auth.me.data.code'),
            // Like Wiimo: a countdown that can be stopped (Support\AccountDeletion).
            'part' => [
                'title' => 'Delete account',
                'text' => "This starts a {$deletionDays}-day countdown, and you can cancel any time before it ends.",
            ],
            'points' => [
                'You are signed out of every device right away.',
                "After {$deletionDays} days, your account is deleted for good.",
                'Sign in again before then and choose Keep my account to stop it.',
            ],
            // Something unsettled (a paid registration coming up, a payment being checked…): no form until it is.
            'blockers' => $deletionBlockers,
            'form' => 'user-delete-account',
            'data' => [],
        ],
    ];
@endphp

@extends($layout)

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Settings']))
@section('meta-description', \Iquesters\Foundation\Helpers\MetaHelper::description('Update your profile information and password.'))

@section('content')
@include('usermanagement::profile.partials.tabs')

<div class="row g-4">
    <div class="col-12 col-md-4 col-lg-3">
        <div class="nav flex-md-column nav-pills gap-1" id="settingsNav" role="tablist" aria-orientation="vertical">
            @foreach ($panes as $key => $pane)
                <button class="nav-link text-start {{ $active === $key ? 'active' : '' }}"
                        id="settings-{{ $key }}-tab" data-section="{{ $key }}"
                        data-bs-toggle="pill" data-bs-target="#settings-{{ $key }}" type="button" role="tab"
                        aria-controls="settings-{{ $key }}" aria-selected="{{ $active === $key ? 'true' : 'false' }}">
                    <i class="{{ $pane['icon'] }} me-1"></i>{{ $pane['label'] }}
                </button>
            @endforeach
        </div>
    </div>

    <div class="col-12 col-md-8 col-lg-9">
        <div class="tab-content settings-panes">
            @foreach ($panes as $key => $pane)
                <div class="tab-pane fade {{ $active === $key ? 'show active' : '' }}" id="settings-{{ $key }}" role="tabpanel" aria-labelledby="settings-{{ $key }}-tab">
                    <h6 class="fw-semibold mb-1">{{ $pane['title'] }}</h6>
                    <p class="text-muted small mb-3">{{ $pane['text'] }}</p>
                    @if (! empty($pane['download']))
                        @include('usermanagement::profile.partials.download-data', ['codeUrl' => $pane['download']])
                    @endif
                    @if (! empty($pane['part']))
                        <h6 class="fw-semibold mb-1 text-danger border-top pt-3" id="delete-account">{{ $pane['part']['title'] }}</h6>
                        <p class="text-muted small mb-3">{{ $pane['part']['text'] }}</p>
                    @endif
                    @if (! empty($pane['points']))
                        <ul class="small text-muted mb-3 ps-3">
                            @foreach ($pane['points'] as $point)
                                <li>{{ $point }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @if (! empty($pane['current']))
                        <ul class="list-unstyled small border rounded-3 px-3 py-2 mb-3">
                            @foreach ($pane['current'] as $item)
                                <li class="py-1">
                                    <i class="{{ $item['icon'] }} text-muted me-1"></i>{{ $item['value'] }}
                                    @if ($item['verified'])
                                        <span class="badge text-bg-success ms-1">Verified</span>
                                    @else
                                        <span class="badge text-bg-secondary ms-1">Not verified</span>
                                    @endif
                                    @if ($item['note'])
                                        <span class="text-muted ms-1">· {{ $item['note'] }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @if (! empty($pane['blockers']))
                        <div class="alert alert-warning small mb-0" role="alert">
                            <div class="fw-semibold mb-1">{{ __('Finish or cancel these first:') }}</div>
                            <ul class="mb-0 ps-3">
                                @foreach ($pane['blockers'] as $blocker)
                                    <li>{{ $blocker }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @else
                        @include('userinterface::components.form', [
                            'id' => $pane['form'],
                            'form_mode' => 'edit',
                            'formData' => $pane['data'] ? json_encode($pane['data']) : '',
                        ])
                    @endif
                </div>
            @endforeach
        </div>
    </div>
</div>
@endsection

@push('styles')
<link rel="stylesheet" href="{{ \Iquesters\UserManagement\Support\Assets::url('css/profile.css') }}">
@endpush

@push('scripts')
<script src="{{ \Iquesters\UserManagement\Support\Assets::url('js/profile-settings.js') }}"></script>
@endpush
