@extends('errors.layout')

@section('code', '503')
@section('label', 'Under maintenance')
@section('title', 'Maintenance Mode')
@section('message', "We're performing scheduled maintenance. We'll be back shortly.")
@section('tone', 'avert')
@section('action')
    <a href="javascript:window.location.reload();" class="bouton">Try Again</a>
@endsection
