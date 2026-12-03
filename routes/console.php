<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('academiq:expire-requests')->hourly();
Schedule::command('academiq:purge-biometrics')->daily();
