@extends('errors.layout')

@section('title', $exception->getStatusCode() === 503 ? 'Not available right now' : 'Something went wrong')

@section('message', 'Try again in a few minutes. Your computers keep backing up in the meantime.')
