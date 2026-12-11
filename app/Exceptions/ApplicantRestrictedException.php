<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

/**
 * Pengajuan ditolak karena pemohon tercatat aktif pada Daftar Pembatasan Pemohon untuk aset tersebut.
 */
class ApplicantRestrictedException extends ValidationException {}
