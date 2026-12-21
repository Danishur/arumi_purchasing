/// Alamat API di hosting.
///
/// SEMUA aplikasi (Windows & Android) memakai alamat yang sama, jadi
/// tidak perlu laptop yang menyala. Cukup ubah baris di bawah kalau
/// domain / folder API berpindah. Wajib diakhiri "/".
class ApiConfig {
  static const String baseUrl = 'https://arumi-sn-employee.com/api/';

  /// Batas waktu tunggu jawaban server (detik).
  static const int timeoutSeconds = 30;
}
