@props(['commit'])
@if (filled($commit['hash']) || filled($commit['message']))
<p class="commit">@if (filled($commit['hash']))<span class="code">{{ $commit['hash'] }}</span> @endif{{ $commit['message'] }}</p>
@endif
@if (filled($commit['author']) || filled($commit['branch']))
<p class="commit-by">{{ $commit['author'] }}@if (filled($commit['branch'])){{ filled($commit['author']) ? ' on ' : 'On ' }}<span class="code">{{ $commit['branch'] }}</span>@endif</p>
@endif
