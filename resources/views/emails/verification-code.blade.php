<h1>Heroes Church email verification</h1>

<p>Your verification code is:</p>

<p style="font-size: 24px; font-weight: bold; letter-spacing: 4px;">
    {{ $otp }}
</p>

<p>This code expires in 10 minutes. If you did not request this, you may ignore this email.</p>
@if ($visitorActivation)
    <p>Your visitor account is awaiting activation. Use the link below and enter this code to choose your password.</p>
    <p><a href="{{ $activationUrl }}">Activate visitor account</a></p>
@endif
