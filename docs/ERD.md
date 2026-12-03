# Diagram Relasi Database CodeMif

```mermaid
erDiagram
    categories ||--o{ courses : "memiliki"
    schools ||--o{ school_grade_promotions : "menjalankan kenaikan kelas"
    users ||--o{ school_grade_promotions : "memproses"
    schools ||--o{ school_student_grade_history : "menyimpan riwayat"
    users ||--o{ school_student_grade_history : "memiliki riwayat kelas"
    school_classes ||--o{ school_student_grade_history : "kelas sebelumnya"
    users ||--o{ courses : "membuat (created_by)"
    courses ||--o{ modules : "berisi"
    modules ||--o{ lessons : "berisi"
    users ||--o{ enrollments : "mengikuti"
    courses ||--o{ enrollments : "diikuti"
    lessons ||--o{ enrollments : "last_lesson"
    users ||--o{ lesson_progress : "mencatat"
    lessons ||--o{ lesson_progress : "dicatat"
    courses ||--o{ quizzes : "memiliki"
    lessons ||--o{ quizzes : "terkait (opsional)"
    quizzes ||--o{ questions : "berisi"
    questions ||--o{ question_options : "memiliki"
    users ||--o{ quiz_attempts : "mengerjakan"
    quizzes ||--o{ quiz_attempts : "dikerjakan"
    quiz_attempts ||--o{ user_answers : "berisi"
    questions ||--o{ user_answers : "dijawab"
    question_options ||--o{ user_answers : "dipilih"
    users ||--o{ user_projects : "menyimpan"
    users ||--o{ user_achievements : "meraih"
    achievements ||--o{ user_achievements : "diraih"
    users ||--o{ learning_activity : "aktivitas harian"
    users ||--o{ activity_log : "riwayat"
    users ||--o{ password_resets : "meminta reset"
    users ||--o{ notifications : "menerima"
    users ||--o{ announcements : "membuat (created_by)"
```

## Penjelasan tabel

| Tabel | Fungsi |
|---|---|
| `categories` | Kategori kursus (Web Frontend, Backend, dst). |
| `users` | Akun dan progres belajar; tingkat sekolah (`grade_level`) serta status pendidikan (`school_student_status`) terpisah dari status login. |
| `school_grade_promotions` | Catatan proses kenaikan tahunan per sekolah; satu tahun ajaran hanya dapat diproses sekali. |
| `school_student_grade_history` | Riwayat tingkat dan kelas siswa per tahun ajaran, termasuk tingkat sebelum dipromosikan. |
| `courses` | Kursus: kategori, level, bahasa, durasi, status aktif. |
| `modules` | Bagian dalam kursus, diurutkan `sort_order`. |
| `lessons` | Pelajaran: teori, contoh kode, penjelasan, latihan, tugas proyek, durasi, XP. |
| `enrollments` | Kursus yang diikuti user; satu user hanya sekali per kursus (UNIQUE). |
| `lesson_progress` | Status tiap pelajaran per user. Kolom `xp_awarded` mencegah XP ganda. |
| `quizzes` | Kuis milik kursus (opsional terkait pelajaran), nilai lulus, XP. |
| `questions` | Soal: pilihan ganda, benar/salah, melengkapi kode, debugging. |
| `question_options` | Pilihan jawaban dan penanda `is_correct` (hanya dibaca backend). |
| `quiz_attempts` | Satu baris per percobaan: skor, persentase, lulus, XP. |
| `user_answers` | Jawaban per soal dalam satu percobaan; dinilai oleh backend. |
| `user_projects` | Proyek HTML/CSS/JS yang disimpan dari playground. |
| `achievements` | Definisi badge dan kriterianya. |
| `user_achievements` | Badge yang sudah diraih user (UNIQUE per user-badge). |
| `learning_activity` | Ringkasan harian (menit, pelajaran, XP) untuk grafik mingguan dan streak. |
| `activity_log` | Riwayat aktivitas terakhir yang tampil di dashboard. |
| `password_resets` | Hash SHA-256 token reset, masa berlaku, status pemakaian. |
| `notifications` | Notifikasi per user. |
| `login_attempts` | Catatan percobaan login untuk pembatasan (rate limiting). |
| `announcements` | Pengumuman dari admin. |

## Aturan ON DELETE
- Data milik user (progres, jawaban, proyek, notifikasi) dihapus otomatis saat user dihapus (`CASCADE`), sehingga fitur hapus akun bersih.
- Riwayat kelas mengikuti kebijakan penghapusan akun dan sekolah (`CASCADE`); kelas yang dihapus hanya mengosongkan referensi kelas pada riwayat (`SET NULL`).
- `courses.category_id` memakai `RESTRICT`: kategori yang masih dipakai tidak bisa dihapus.
- Kolom `created_by`, `last_lesson_id`, `quizzes.lesson_id`, dan `user_answers.option_id` memakai `SET NULL` agar riwayat tidak ikut hilang.
- Semua relasi memakai `ON UPDATE CASCADE`.
