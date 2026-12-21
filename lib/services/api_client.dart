import 'dart:async';
import 'dart:collection';
import 'dart:convert';
import 'dart:io';

import '../config/api_config.dart';

/// Error dari server / jaringan dengan pesan siap tampil ke user.
class ApiException implements Exception {
  final String message;
  final int? statusCode;
  ApiException(this.message, [this.statusCode]);
  @override
  String toString() => message;
}

/// Satu baris hasil query (meniru `ResultRow` milik mysql1 supaya kode
/// lama `row.fields` tetap jalan).
class ApiResultRow {
  final Map<String, dynamic> fields;
  ApiResultRow(this.fields);
  dynamic operator [](String key) => fields[key];
}

/// Hasil query: daftar baris + `insertId` / `affectedRows`.
class ApiResults extends ListBase<ApiResultRow> {
  final List<ApiResultRow> _rows;
  final int? insertId;
  final int? affectedRows;
  ApiResults(this._rows, {this.insertId, this.affectedRows});

  @override
  int get length => _rows.length;
  @override
  set length(int value) => throw UnsupportedError('read-only');
  @override
  ApiResultRow operator [](int index) => _rows[index];
  @override
  void operator []=(int index, ApiResultRow value) =>
      throw UnsupportedError('read-only');
}

/// "Koneksi" ke API. `query(sql, [params])` bentuknya sama dengan mysql1
/// sehingga ratusan baris SQL lama tidak perlu diubah.
class ApiConnection {
  final ApiClient _client;
  ApiConnection(this._client);

  Future<ApiResults> query(String sql, [List<Object?>? values]) async {
    final res = await _client.post('query', {
      'sql': sql,
      'params': (values ?? const <Object?>[]).map(_encodeParam).toList(),
    });
    final cols = (res['columns'] as List? ?? const [])
        .map((c) => Map<String, dynamic>.from(c as Map))
        .toList();
    final rows = <ApiResultRow>[];
    for (final raw in (res['rows'] as List? ?? const [])) {
      final list = raw as List;
      final map = <String, dynamic>{};
      for (var i = 0; i < cols.length; i++) {
        map[cols[i]['name'] as String] =
            _decode(list[i], (cols[i]['type'] ?? '').toString());
      }
      rows.add(ApiResultRow(map));
    }
    final insertId = (res['insert_id'] as num?)?.toInt();
    return ApiResults(
      rows,
      insertId: (insertId == null || insertId == 0) ? null : insertId,
      affectedRows: (res['affected'] as num?)?.toInt(),
    );
  }

  static String _two(int n) => n.toString().padLeft(2, '0');

  static Object? _encodeParam(Object? v) {
    if (v is DateTime) {
      return '${v.year.toString().padLeft(4, '0')}-${_two(v.month)}-${_two(v.day)} '
          '${_two(v.hour)}:${_two(v.minute)}:${_two(v.second)}';
    }
    if (v is bool) return v ? 1 : 0;
    if (v is num || v is String || v == null) return v;
    return v.toString();
  }

  static dynamic _decode(dynamic v, String type) {
    if (v == null) return null;
    switch (type) {
      case 'NEWDECIMAL':
      case 'DECIMAL':
      case 'FLOAT':
      case 'DOUBLE':
        if (v is num) return v.toDouble();
        return double.tryParse(v.toString()) ?? 0.0;
      case 'DATE':
      case 'DATETIME':
      case 'TIMESTAMP':
        final s = v.toString();
        if (s.startsWith('0000')) return null;
        final d = DateTime.tryParse(s.replaceFirst(' ', 'T'));
        if (d == null) return s;
        return DateTime.utc(d.year, d.month, d.day, d.hour, d.minute, d.second);
      default:
        return v;
    }
  }
}

/// Pengirim permintaan ke API (satu endpoint JSON) + penyimpan token login.
class ApiClient {
  ApiClient._();
  static final ApiClient instance = ApiClient._();

  /// Token login (hanya di memori; hilang saat aplikasi ditutup).
  String? token;

  final HttpClient _http = HttpClient()
    ..connectionTimeout = const Duration(seconds: ApiConfig.timeoutSeconds);

  late final ApiConnection connection = ApiConnection(this);

  Future<Map<String, dynamic>> post(
      String action, Map<String, dynamic> body) async {
    final payload = <String, dynamic>{...body, 'action': action};
    if (token != null) payload['token'] = token;
    try {
      final req = await _http
          .postUrl(Uri.parse('${ApiConfig.baseUrl}index.php'))
          .timeout(const Duration(seconds: ApiConfig.timeoutSeconds));
      req.headers.contentType = ContentType.json;
      req.add(utf8.encode(jsonEncode(payload)));
      final resp =
          await req.close().timeout(const Duration(seconds: ApiConfig.timeoutSeconds));
      final text = await resp
          .transform(utf8.decoder)
          .join()
          .timeout(const Duration(seconds: ApiConfig.timeoutSeconds));
      Map<String, dynamic> data;
      try {
        data = jsonDecode(text) as Map<String, dynamic>;
      } catch (_) {
        throw ApiException(
            'Jawaban server tidak dikenal (kode ${resp.statusCode}). Cek alamat API.',
            resp.statusCode);
      }
      if (data['ok'] != true) {
        throw ApiException(
            (data['error'] ?? 'Terjadi kesalahan di server.').toString(),
            resp.statusCode);
      }
      return data;
    } on ApiException {
      rethrow;
    } on TimeoutException {
      throw ApiException('Server tidak menjawab. Cek koneksi internet.');
    } on SocketException catch (e) {
      throw ApiException(
          'Tidak bisa terhubung ke server. Cek koneksi internet.\n(${e.message}${e.osError != null ? ' / ${e.osError!.message}' : ''})');
    } on HandshakeException catch (e) {
      throw ApiException('Koneksi aman (HTTPS) ke server gagal.\n(${e.message})');
    } on HttpException catch (e) {
      throw ApiException('Kesalahan HTTP: ${e.message}');
    }
  }
}
