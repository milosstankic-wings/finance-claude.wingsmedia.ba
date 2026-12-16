<?php

namespace App\Domain\Documents;

use RuntimeException;

/** Fajl nije primljen: poruka je namijenjena korisniku (tip, veličina, oštećen sadržaj). */
class IntakeException extends RuntimeException {}
