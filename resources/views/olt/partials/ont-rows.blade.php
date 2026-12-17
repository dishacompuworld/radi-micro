@foreach($onts as $ont)
    @include('olt.partials.ont-row', ['ont' => $ont, 'readOnly' => $readOnly])
@endforeach
