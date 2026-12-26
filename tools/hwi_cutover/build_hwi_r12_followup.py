#!/usr/bin/env python3
"""Compatibility entry point for the official HWI R13 builder."""
from pathlib import Path
import runpy

if __name__ == '__main__':
    runpy.run_path(str(Path(__file__).resolve().parents[1] / 'build_release_1_63_13.py'), run_name='__main__')
