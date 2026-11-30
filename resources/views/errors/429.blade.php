@extends('errors.layout')

@section('code', '429')
@section('label', 'Too many requests')
@section('title', 'Slow Down')
@section('message', 'Too many requests in a short time. Wait a moment and try again.')
@section('tone', 'avert')
@section('action')
    <a href="javascript:window.location.reload();" class="bouton">Try Again</a>
@endsection
