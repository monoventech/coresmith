@props(['url'])
<table class="action" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="action-cell">
<table cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="button-cell">
<a href="{{ $url }}" class="button" target="_blank" rel="noopener">{!! $slot !!}</a>
</td>
</tr>
</table>
</td>
</tr>
</table>
