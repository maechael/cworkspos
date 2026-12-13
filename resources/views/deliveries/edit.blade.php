@extends('layouts.app', ['title' => 'Edit delivery DR-'.str_pad($delivery->id, 5, '0', STR_PAD_LEFT)])

@section('actions')
    <a href="{{ route('deliveries.show', $delivery) }}" class="btn btn-secondary">Cancel</a>
@endsection

@section('content')
    <div data-react="Receiving" data-props='@json($props)'></div>
@endsection
