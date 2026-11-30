@extends('errors.layout')

@section('code', '419')
@section('label', 'Session expired')
@section('title', 'Page Expired')
@section('message', 'Your session has expired. Reload the page and try again.')
@section('tone', 'avert')
@section('action')
    <a href="javascript:window.location.reload();" class="bouton">Reload</a>
@endsection
