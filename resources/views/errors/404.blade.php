@extends('errors.layout')

@section('code', '404')
@section('label', 'Not found')
@section('title', 'Page not found')
@section('message', "The page you're looking for doesn't exist or has been moved.")
@section('tone', 'neutre')
@section('action')
    <a href="/dashboard" class="bouton">Back to the dashboard</a>
@endsection
