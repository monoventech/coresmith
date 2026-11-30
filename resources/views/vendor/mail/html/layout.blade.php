@props(['preview' => null])
@php($display = App\Notifications\Mail\MailFonts::display())
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" xmlns="http://www.w3.org/1999/xhtml">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="x-apple-disable-message-reformatting">
<meta name="format-detection" content="telephone=no, date=no, address=no, email=no">
<meta name="color-scheme" content="light dark">
<meta name="supported-color-schemes" content="light dark">
<title>Coresmith</title>
@if ($display !== null)
<style>
@font-face { font-family: 'Bespoke Slab'; src: url('{{ $display }}') format('woff2'); font-weight: 300 800; font-display: swap; }
</style>
@endif
<style>
@media only screen and (max-width: 600px) {
.frame { width: 100% !important; }
.gutter { padding: 0 12px !important; }
.brand { padding: 24px 20px 16px !important; }
.card-cell { padding: 24px 20px 8px !important; }
.footer { padding: 20px 20px 40px !important; }
h1 { font-size: 24px !important; line-height: 30px !important; }
}
</style>
<style>
:root { color-scheme: light dark; supported-color-schemes: light dark; }
@media (prefers-color-scheme: dark) {
body, .canvas { background-color: #13110d !important; }
.card { background-color: #1b1815 !important; border-color: #2d2926 !important; }
h1, p, .fact-value { color: #e8e5df !important; }
.trail, .fact-label, .footer p { color: #96918c !important; }
.facts-cell { background-color: #25221f !important; }
a { color: #ffac7b !important; }
.button { background-color: #fb864d !important; border-color: #fb864d !important; color: #16120e !important; }
.dot-danger { background-color: #de4e4b !important; }
.dot-warning { background-color: #e8a127 !important; }
.dot-success { background-color: #56ae6c !important; }
.dot-neutral { background-color: #96918c !important; }
.logo-light { display: none !important; }
.logo-dark { display: block !important; max-height: none !important; }
}
</style>
{!! $head ?? '' !!}
</head>
<body class="canvas">
@if (filled($preview))
<div class="preview" style="display: none; font-size: 1px; line-height: 1px; max-height: 0; max-width: 0; opacity: 0; overflow: hidden; mso-hide: all;">{{ $preview }}{!! str_repeat('&#847;&zwnj;&nbsp;', 60) !!}</div>
@endif
<table class="canvas" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="gutter" align="center">
<table class="frame" width="560" cellpadding="0" cellspacing="0" role="presentation">
{!! $header ?? '' !!}
<tr>
<td>
<table class="card" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="card-cell">
{!! Illuminate\Mail\Markdown::parse($slot) !!}
</td>
</tr>
</table>
</td>
</tr>
{!! $footer ?? '' !!}
</table>
</td>
</tr>
</table>
</body>
</html>
