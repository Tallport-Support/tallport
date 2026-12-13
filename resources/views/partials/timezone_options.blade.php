@foreach (require resource_path('data/timezones.php') as $timezone => $timezone_name)
    @if (str_starts_with($timezone, '--SEPARATOR'))
        <option value="{{ $timezone }}" disabled="disabled">{{ $timezone_name }}</option>
    @else
        <option value="{{ $timezone }}" @if ($current_timezone == $timezone)selected="selected"@endif>{{ $timezone_name }}</option>
    @endif
@endforeach
