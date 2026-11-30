@extends('errors.layout')

@section('code', '500')
@section('label', 'Error detected')
@section('title', 'Server Error')
@section('message', "Something went wrong on our end. We've been notified and are working on it.")
@section('tone', 'erreur')
@section('action')
    <a href="/dashboard" class="bouton">Back to Dashboard</a>
@endsection
