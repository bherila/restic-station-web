@extends('layouts.plain')

@section('title', 'Sign in')

@section('content')
    @if ($ready)
        <p class="mt-3 text-stone-700">See the backups of your computers in one place.</p>
        <a href="{{ route('oauth.redirect') }}"
           class="mt-6 flex min-h-11 items-center justify-center rounded-lg bg-stone-900 px-4 font-medium text-white hover:bg-stone-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-stone-900">
            Continue to sign in
        </a>
    @else
        <p class="mt-3 text-stone-700">Sign-in isn’t set up on this server yet. The README explains how to connect it to auth-manager.</p>
    @endif
@endsection
