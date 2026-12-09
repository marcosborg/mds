@extends('layouts.admin')

@section('content')

<div class='row'>
    <div class='col-md-12'>
        <div class="panel panel-default">
            <div class="panel-heading">
                @lang('global.app_csvImport')
            </div>

            <div class="panel-body table-responsive">
                <form class="form-horizontal" method="POST" action="{{ route($routeName) }}">
                    {{ csrf_field() }}
                    <input type="hidden" name="filename" value="{{ $filename }}" />
                    @if(isset($filenames) && is_array($filenames))
                        @foreach($filenames as $storedFilename)
                            <input type="hidden" name="filenames[]" value="{{ $storedFilename }}" />
                        @endforeach
                    @endif
                    <input type="hidden" name="hasHeader" value="{{ $hasHeader }}" />
                    <input type="hidden" name="modelName" value="{{ $modelName }}" />
                    <input type="hidden" name="redirect" value="{{ $redirect }}" />

                    @if($modelName === 'Adjustment')
                        <p>
                            Associe a coluna com o nome do motorista a «Motorista (nome)».
                            Em «Todas as empresas», cada ajuste fica associado à empresa do respetivo motorista.
                            Se houver nomes iguais, pode selecionar a empresa e tentar novamente.
                        </p>
                    @endif

                    <table class="table">
                        @if(isset($headers))
                            <tr>
                                @foreach($headers as $field)
                                    <th>{{ $field }}</th>
                                @endforeach
                            </tr>
                        @endif
                        @if($lines)
                            @foreach($lines as $line)
                                <tr>
                                    @foreach($line as $field)
                                        <td>{{ $field }}</td>
                                    @endforeach
                                </tr>
                            @endforeach
                        @endif
                        <tr>
                            @foreach($headers as $key => $header)
                                <td>
                                    <select name="fields[{{ $key }}]">
                                        <option value=''>Please select</option>
                                        @foreach($fillables as $k => $fillable)
                                            <option value="{{ $fillable }}" {{ strtolower(trim($header)) === strtolower($fillable) ? 'selected' : '' }}>{{ $modelName === 'Adjustment' ? (['drivers' => 'Motorista (nome)', 'name' => 'Nome do ajuste'][$fillable] ?? $fillable) : $fillable }}</option>
                                        @endforeach
                                    </select>
                                </td>
                            @endforeach
                        </tr>
                    </table>

                    <button type="submit" class="btn btn-primary">
                        @lang('global.app_import_data')
                    </button>
                </form>
            </div>
        </div>
    </div>
</div>

@endsection
