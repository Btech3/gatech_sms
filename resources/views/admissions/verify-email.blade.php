<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>Verify application email</title>
</head>
<body>
    <main>
        <h1>Verify your email address</h1>
        <p>Confirm that you control the email address used for this application.</p>
        <form method="post" action="{{ route('api.v1.auth.admissions.public.verify-email', ['application' => $applicationReference]) }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <button type="submit">Confirm email address</button>
        </form>
    </main>
</body>
</html>
