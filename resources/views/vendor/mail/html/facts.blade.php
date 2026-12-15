@props(['facts' => []])
<x-mail::row>
<table class="facts" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
@foreach ($facts as $fact)
@if (!$loop->first)
<td class="between between-wide" width="12">&nbsp;</td>
@endif
<td class="fact{{ mb_strlen($fact['value']) > 20 ? ' fact-wide' : '' }}" width="{{ App\Notifications\Mail\CoresmithMail::columnWidth(count($facts), 12) }}" valign="top">
<div class="fill fill-{{ $fact['fill']->value }}">&nbsp;</div>
<p class="fact-value{{ $fact['count'] ? ' fact-count' : '' }}{{ $fact['code'] ? ' code' : '' }}">{{ $fact['value'] }}</p>
<p class="fact-label">{{ $fact['label'] }}</p>
</td>
@endforeach
</tr>
</table>
</x-mail::row>
