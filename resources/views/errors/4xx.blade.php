@extends('errors.layout')

@php($status = $exception->getStatusCode())

@section('title', match ($status) {
    403 => 'You don’t have access',
    404 => 'Page not found',
    429 => 'Too many tries',
    default => 'That didn’t work',
})

@section('message', match ($status) {
    403 => $exception->getMessage() ?: 'Your account can’t open this page.',
    404 => 'There is nothing at this address.',
    429 => 'Wait a minute, then try again.',
    default => 'Go back to the start page and try again.',
})
