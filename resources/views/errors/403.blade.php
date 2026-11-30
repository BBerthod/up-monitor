@extends('errors.layout')

@section('code', '403')
@section('label', 'Forbidden')
@section('title', 'Access Denied')
@section('message', 'You do not have permission to open this page.')
@section('tone', 'neutre')
@section('action')
    <a href="/dashboard" class="bouton">Back to Dashboard</a>
@endsection
