@props(['url'])
<tr>
<td class="brand">
<a href="{{ $url }}">
<img class="logo-light" src="{{ asset('coresmith-lockup-on-light.png') }}" width="160" height="26" alt="{{ trim(strip_tags($slot)) }}" style="display: block; width: 160px; height: auto; border: 0;">
<!--[if !mso]><!--><img class="logo-dark" src="{{ asset('coresmith-lockup-on-dark.png') }}" width="160" height="26" alt="{{ trim(strip_tags($slot)) }}" style="display: none; width: 160px; height: auto; max-height: 0; border: 0;"><!--<![endif]-->
</a>
</td>
</tr>
