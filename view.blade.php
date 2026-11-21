@php
  $lib = '/blueprint_extensions/prmhosting/lib';
  if (!is_dir($lib)) { $lib = base_path('.blueprint/extensions/prmhosting/lib'); }
  if (!is_dir($lib)) { $lib = dirname(__DIR__) . '/prmhosting/lib'; }
  require_once rtrim($lib, '/').'/Settings.php';
  require_once rtrim($lib, '/').'/EdgeRouter.php';
  $cfg = \PrmHosting\Settings::get();
  $edge = \PrmHosting\EdgeRouter::status();
  $routes = $edge['routes'] ?? [];
@endphp

<link rel="stylesheet" href="/assets/extensions/prmhosting/admin.style.css?v=1.5.2">

<div class="prmhosting-admin">
  <div class="box box-primary">
    <div class="box-header with-border">
      <h3 class="box-title">Edge nginx (CF → Host → site)</h3>
      <div class="box-tools pull-right">
        @if (!empty($edge['available']))
          <span class="label label-success">aktif</span>
        @else
          <span class="label label-danger">conf dir yok</span>
        @endif
      </div>
    </div>
    <div class="box-body">
      <p class="text-muted">
        Cloudflare A → makine <code>:80</code> → <code>server_name</code> → Wings allocation port.
        Domain panelden kaydedilince vhost otomatik yazılır.
      </p>

      <div class="row meta-row">
        <div class="col-md-4"><strong>Conf:</strong> <code>{{ $edge['conf_dir'] ?? '—' }}</code></div>
        <div class="col-md-4"><strong>Upstream:</strong> <code>{{ $edge['upstream_host'] ?? '—' }}</code></div>
        <div class="col-md-4"><strong>Vhost:</strong> {{ (int) ($edge['count'] ?? 0) }}</div>
      </div>

      <div class="toolbar">
        <form method="post" action="/extensions/prmhosting/admin/edge/rebuild" style="display:inline">
          @csrf
          <button class="btn btn-primary btn-sm" type="submit">Tüm domainleri yeniden yaz</button>
        </form>
        <a class="btn btn-default btn-sm" href="/admin/extensions/prmhosting">Yenile</a>
      </div>

      @if (empty($routes))
        <div class="alert alert-info" style="margin-bottom:0">
          Henüz vhost yok. Bir siteye domain kaydet veya “yeniden yaz”ı çalıştır.
        </div>
      @else
        <div class="table-responsive">
          <table class="table table-striped table-condensed" style="margin-bottom:0">
            <thead>
              <tr>
                <th>Domain / server_name</th>
                <th>Upstream</th>
                <th>Dosya</th>
                <th>Server</th>
                <th>Güncelleme</th>
                <th style="width:120px"></th>
              </tr>
            </thead>
            <tbody>
              @foreach ($routes as $row)
                <tr>
                  <td>
                    <code>{{ $row['server_names'] ?: '—' }}</code>
                    @if (!empty($row['domain']))
                      <div class="text-muted" style="font-size:12px">{{ $row['domain'] }}</div>
                    @endif
                    @if (!empty($row['aliases']))
                      <div class="text-muted" style="font-size:12px">alias: {{ implode(', ', $row['aliases']) }}</div>
                    @endif
                  </td>
                  <td><code>{{ $row['upstream'] ?: '—' }}</code></td>
                  <td><code>{{ $row['file'] }}</code></td>
                  <td>{{ $row['uuid_short'] ?: '—' }}</td>
                  <td class="text-muted" style="font-size:12px">
                    {{ !empty($row['mtime']) ? date('Y-m-d H:i', $row['mtime']) : '—' }}
                  </td>
                  <td class="text-right">
                    <button
                      type="button"
                      class="btn btn-xs btn-default"
                      onclick="(function(id){var el=document.getElementById(id); if(el){el.style.display=el.style.display==='none'?'table-row':'none';}})('edge-body-{{ $row['slug'] }}')"
                    >Conf</button>
                    <form method="post" action="/extensions/prmhosting/admin/edge/delete" style="display:inline" onsubmit="return confirm('Bu vhost silinsin mi?');">
                      @csrf
                      <input type="hidden" name="slug" value="{{ $row['slug'] }}">
                      <button class="btn btn-xs btn-danger" type="submit">Sil</button>
                    </form>
                  </td>
                </tr>
                <tr id="edge-body-{{ $row['slug'] }}" style="display:none">
                  <td colspan="6"><pre class="edge-conf">{{ $row['body'] ?? '' }}</pre></td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      @endif
    </div>
  </div>

  <div class="box box-default">
    <div class="box-header with-border">
      <h3 class="box-title">PRM Hosting paketleri</h3>
    </div>
    <div class="box-body">
      <p class="text-muted">Nginx egg varsayılanları ve paket şablonları. Next panel <code>/api/hosting</code> bu değerleri kullanır.</p>
      <form method="post" action="/extensions/prmhosting/admin/save">
        @csrf
        <div class="row">
          <div class="col-md-3 form-group">
            <label>Nest ID</label>
            <input class="form-control" name="nest_id" type="number" value="{{ (int) $cfg['nest_id'] }}">
          </div>
          <div class="col-md-3 form-group">
            <label>Egg ID</label>
            <input class="form-control" name="egg_id" type="number" value="{{ (int) $cfg['egg_id'] }}">
          </div>
          <div class="col-md-3 form-group">
            <label>Node ID</label>
            <input class="form-control" name="node_id" type="number" value="{{ (int) $cfg['node_id'] }}">
          </div>
          <div class="col-md-3 form-group">
            <label>Owner ID</label>
            <input class="form-control" name="owner_id" type="number" value="{{ (int) $cfg['owner_id'] }}">
          </div>
        </div>
        <div class="form-group">
          <label>Docker image</label>
          <input class="form-control" name="docker_image" value="{{ $cfg['docker_image'] }}">
        </div>
        <div class="form-group">
          <label>Startup</label>
          <input class="form-control" name="startup" value="{{ $cfg['startup'] }}">
        </div>
        <div class="form-group">
          <label>Packages JSON</label>
          <textarea class="form-control" name="packages_json" rows="14">{{ json_encode($cfg['packages'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</textarea>
        </div>
        <button class="btn btn-primary" type="submit">Kaydet</button>
      </form>
    </div>
  </div>
</div>
