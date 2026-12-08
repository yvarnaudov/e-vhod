<!DOCTYPE html>
<html lang="bg">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ __('epay.web.redirect_title') }}</title>
    <style>
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 16px/1.5 system-ui, sans-serif; background: #f6f7fb; color: #14172b; }
        main { max-width: 28rem; padding: 2rem; text-align: center; }
        button { min-height: 44px; padding: 0 1.25rem; border: 0; border-radius: 10px; background: #4540c9; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
        p { color: #42474e; }
    </style>
</head>
<body>
    <main>
        <h1 style="font-size:1.25rem">{{ __('epay.web.redirect_title') }}</h1>
        <p>{{ __('epay.web.redirect_text', ['amount' => $amount]) }}</p>
        <form id="epay" method="post" action="{{ $form['action'] }}">
            @foreach ($form['fields'] as $name => $value)
                <input type="hidden" name="{{ $name }}" value="{{ $value }}">
            @endforeach
            <button type="submit">{{ __('epay.web.redirect_button') }}</button>
        </form>
    </main>
    <script>document.getElementById('epay').submit();</script>
</body>
</html>
