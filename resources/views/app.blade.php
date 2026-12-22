@php
    $appTitle = trim((string) config('app.name', 'Enterprise ERP'));
    if ($appTitle === '' || strcasecmp($appTitle, 'Laravel') === 0 || strcasecmp($appTitle, 'Stock Manager') === 0) {
        $appTitle = 'Enterprise ERP';
    }
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="theme-color" content="#5b52e5">
    <meta name="description" content="Enterprise Resource Planning — HRMS, Attendance, Payroll, Leave Management, Procurement, Sales & Double-Entry Accounting">
    <title>{{ $appTitle }}</title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg?v=2">
    <link rel="icon" type="image/x-icon" href="/favicon.ico?v=2">
    <link rel="shortcut icon" href="/favicon.ico?v=2">
    <script>
        (function () {
            try {
                if (localStorage.getItem('erp_theme') === 'dark') {
                    document.documentElement.classList.add('dark-layout');
                }
            } catch (e) {}
        })();
    </script>
    @vite(['resources/css/app.css','resources/js/app.js'])
</head>
<body>
    <div id="app"></div>
</body>
</html>
