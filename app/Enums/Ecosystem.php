<?php

namespace App\Enums;

enum Ecosystem: string
{
    case Go = 'go';
    case Npm = 'npm';
    case Runtime = 'runtime';
    case Image = 'image';
    /** C and C++ libraries pulled in from git (CMake, CPM, submodules): named by repository, e.g. github.com/madler/zlib, at a tag or commit. */
    case Cpp = 'cpp';
}
