{{-- How to delete an account: public (the app stores ask for a page like this). Signed-in people go straight to Settings. --}}
@extends(app('auth.layout'))

@section('page-title', \Iquesters\Foundation\Helpers\MetaHelper::make(['Delete your account']))
@section('meta-description', \Iquesters\Foundation\Helpers\MetaHelper::description('How to delete your account and what happens to your information.'))
@section('auth-card-class', 'col-md-8 col-lg-6')

@section('content')
<article class="w-100 text-start">
    <h1 class="h5 mb-2">{{ __('Delete your account') }}</h1>
    <p class="text-muted">You can delete your account yourself, in the app or on this website.</p>

    <h2 class="h6 fw-semibold mt-3">How</h2>
    <ol class="small">
        <li>Sign in with the email address or mobile number of your account.</li>
        <li>Open <strong>Settings</strong> (in the app: <strong>Profile</strong>) and open <strong>Your data &amp; account</strong>.</li>
        <li>Under <strong>Delete account</strong>, tick the box and press <strong>Delete account</strong>.</li>
    </ol>

    <h2 class="h6 fw-semibold mt-3">What happens</h2>
    <ul class="small">
        <li>You are signed out of every device right away.</li>
        <li>After {{ $days }} days your account is deleted for good: your name, email address, mobile number, picture and sign-in details are removed.</li>
        <li>Sign in again before then and choose <strong>Keep my account</strong> to stop it.</li>
        <li>Payments, orders and past registrations are kept without your details, as the organisers' records need them.</li>
        <li>While a paid registration is coming up or a payment is being checked, finish or cancel it first.</li>
    </ul>

    <a href="{{ $signInUrl }}" class="btn btn-primary btn-sm mt-2">{{ __('Sign in to delete your account') }}</a>
</article>
@endsection
