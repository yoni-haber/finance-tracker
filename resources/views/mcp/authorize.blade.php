<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Connect ChatGPT · Finance Tracker</title>
    @vite('resources/css/app.css')
</head>
<body class="bg-zinc-50 text-zinc-900">
<main class="mx-auto max-w-lg space-y-5 px-6 py-16">
    <h1 class="text-2xl font-semibold">Allow ChatGPT to read your finances?</h1>
    <p>Signed in as <strong>{{ $user->email }}</strong>.</p>
    <p>ChatGPT will be able to read your transaction amounts and categories, budgets, payment schedules and net worth snapshots. It cannot change records or make payments.</p>
    <p>Access can renew in the background. Review plugin permissions, including access by Dots, before connecting. Revoke access at any time in Settings → Profile.</p>
    <div class="flex gap-4">
        <form method="post" action="{{ route('passport.authorizations.deny') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button class="rounded-lg border px-4 py-2">Deny</button>
        </form>
        <form method="post" action="{{ route('passport.authorizations.approve') }}">
            @csrf
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <button class="rounded-lg bg-zinc-900 px-4 py-2 text-white">Allow read access</button>
        </form>
    </div>
</main>
</body>
</html>
