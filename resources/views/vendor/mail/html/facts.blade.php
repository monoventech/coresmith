@props(['facts' => []])
<table class="facts-box" width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="facts-cell">
<table class="facts" width="100%" cellpadding="0" cellspacing="0">
@foreach ($facts as $fact)
<tr>
<th class="fact-label" scope="row">{{ $fact['label'] }}</th>
<td class="fact-value{{ $fact['code'] ? ' fact-code' : '' }}">{{ $fact['value'] }}</td>
</tr>
@endforeach
</table>
</td>
</tr>
</table>
