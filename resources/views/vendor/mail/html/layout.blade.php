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
.gutter { padding: 16px 12px 40px !important; }
.logo-cell { padding: 12px 12px 0 !important; }
.header-text { padding: 10px 20px 20px !important; }
h1 { font-size: 26px !important; line-height: 32px !important; }
.body-cell { padding: 20px 8px 20px !important; }
.footer { padding: 20px 8px 0 !important; }
.steps, .steps tbody, .steps tr, .facts, .facts tbody, .facts tr { display: block !important; width: 100% !important; }
.steps { border-top: 1px solid #e7e3de !important; }
.step { border-bottom: 1px solid #e7e3de !important; box-sizing: border-box !important; display: block !important; overflow: hidden !important; padding: 10px 0 !important; width: 100% !important; }
.step .fill { border-radius: 5px !important; float: left !important; height: 10px !important; line-height: 10px !important; margin: 5px 12px 0 0 !important; width: 10px !important; }
.step-name { float: left !important; font-size: 14px !important; line-height: 20px !important; margin: 0 !important; }
.step-status { float: right !important; font-size: 13px !important; line-height: 20px !important; margin: 0 !important; }
.between { display: none !important; }
.segment { width: auto !important; }
.gap { width: 2px !important; }
.gap-wide { width: 3px !important; }
.facts { margin: 0 -12px -16px 0 !important; width: calc(100% + 12px) !important; }
.facts tr { font-size: 0 !important; }
.fact { box-sizing: border-box !important; display: inline-block !important; padding: 0 12px 16px 0 !important; width: 50% !important; }
.fact-wide { width: 100% !important; }
}
</style>
<style>
:root { color-scheme: light dark; supported-color-schemes: light dark; }
@media (prefers-color-scheme: dark) {
body, .canvas { background-color: #13110d !important; }
.header-cell { border: 1px solid #2d2926 !important; }
p { color: #e8e5df !important; }
.trail, .quiet, .step-status, .note, .fact-label, .commit-by, .footer p { color: #96918c !important; }
.failed { color: #ff9e96 !important; }
.steps, .step, .footer { border-color: #2d2926 !important; }
a { color: #ffac7b !important; }
.button-cell, .button { background-color: #fb864d !important; }
.button { color: #16120e !important; }
.fill-success { background-color: #56ae6c !important; }
.fill-danger { background-color: #de4e4b !important; }
.fill-warning { background-color: #e8a127 !important; }
.fill-empty { background-color: #3a3530 !important; }
.fill-stop { background-color: #5a2a27 !important; }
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
<table class="frame" width="600" cellpadding="0" cellspacing="0" role="presentation">
{!! $header ?? '' !!}
<tr>
<td class="body-cell">
{!! Illuminate\Mail\Markdown::parse($slot) !!}
</td>
</tr>
{!! $footer ?? '' !!}
</table>
</td>
</tr>
</table>
</body>
</html>
