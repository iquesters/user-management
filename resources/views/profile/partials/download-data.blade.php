{{-- Settings → Your data & account: Download my data. A code to their own email or mobile, then the file (js/profile-settings.js). --}}
<section class="mb-4" id="download-data" data-code-url="{{ $codeUrl }}">
    <h6 class="fw-semibold mb-1">{{ __('Download my data') }}</h6>
    <p class="text-muted small mb-3">{{ __('Get a file with the details we keep about you. Passwords and codes are left out. We send you a code first, to check it\'s you.') }}</p>

    <button type="button" class="btn btn-sm btn-outline-primary" id="download-my-data">
        <i class="fas fa-fw fa-download me-1"></i>{{ __('Download my data') }}
    </button>

    <div id="download-my-data-code" hidden>
        <p class="small mb-3">{{ __('Enter the code we sent to') }} <strong data-sent-to></strong><span data-sent-by></span>.</p>
        @include('userinterface::components.form', ['id' => 'account-data-code', 'form_mode' => 'edit', 'formData' => ''])
        <button type="button" class="btn btn-sm btn-link px-0 mt-2" id="download-my-data-cancel">{{ __('Cancel') }}</button>
    </div>

    <div id="download-my-data-message" class="small mt-3" role="status" aria-live="polite"></div>
</section>
