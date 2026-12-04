<h1>Heroes Church email verification</h1>

<p>Your verification code is:</p>

<p style="font-size: 24px; font-weight: bold; letter-spacing: 4px;">
    {{ $otp }}
</p>

<p>This code expires in 10 minutes. If you did not request this, you may ignore this email.</p>
@if ($visitorActivation)
    <p>Open HeroesCIMS and choose Activate Visitor Account to enter this code and set your password.</p>
@endif
