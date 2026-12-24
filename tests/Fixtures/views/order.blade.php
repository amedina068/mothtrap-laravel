@extends('layout')

{{-- A comment of two lines
     about $order and $total --}}
@section('title', $title ?? 'Orders')

@section('content')
    <h1>{{ $heading ?? 'Orders' }}</h1>
    {{ $intro ?? '' }}
    @php
        $total = 0;
        $limit = 10;
    @endphp

    @foreach ($orders ?? [] as $order)
        <li>{{ $order->id }}</li>
        <li>{{ $order->customer->name }}</li>
        @if ($order->paid && $total < $limit)
            <b>{!! $order->note !!}</b>
        @endif
    @endforeach

    <p>{{ $footer ?? '' }}</p>
    <p>{{ $footer ?? '' }}</p>
    @include('part', ['value' => $part ?? null])
    <x-card :title="$card ?? 'none'">
        {{ $slotText ?? '' }}
    </x-card>
    <p>{{ $missing['total'] }}</p>
@endsection
