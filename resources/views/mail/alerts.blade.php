@foreach ($entries as [$title, $text])
{!! $title !!}
@if ($text)
{!! $text !!}
@endif

@endforeach
@if ($started)
You get one email when a problem starts, and one when it’s solved.

@endif
Your computers: {!! url('/') !!}
Choose what you hear about: {!! url('/alerts') !!}
