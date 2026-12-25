@extends('layouts.plain')

@section('content')
    <p class="mt-3 text-stone-700">@yield('message')</p>
    <a href="{{ url('/') }}" class="mt-6 inline-flex min-h-11 items-center font-medium underline underline-offset-4">Go to the start page</a>
@endsection
