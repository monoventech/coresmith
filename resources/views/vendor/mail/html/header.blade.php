@props(['url', 'trail' => null, 'headline' => null])
<tr>
<td class="header-cell">
<table width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="logo-cell">
<a href="{{ $url }}"><img class="logo" src="{{ asset('coresmith-email-header-lockup.png') }}" width="128" height="34" alt="Coresmith"></a>
</td>
</tr>
<tr>
<td class="header-text">
@if (!empty($trail['crumbs']))
<p class="trail"><span class="dot dot-{{ $trail['tone'] }}"></span>{{ implode(' / ', $trail['crumbs']) }}</p>
@endif
@if (filled($headline))
<h1>{!! preg_replace('/(?<=[a-z0-9-])\.(?=[a-z])/i', '.<wbr>', e($headline)) !!}</h1>
@endif
</td>
</tr>
</table>
</td>
</tr>
