# Third-party notices

## Marco — hardware inventory helper algorithms

- Project: https://github.com/djlactose/Marco
- Source files adapted:
  - `Marco.Inventory/Collectors/MemoryCollector.cs` — SMBIOS memory type/form-factor mapping and maximum-capacity sanity validation.
  - `Marco.Inventory/Collectors/StorageCollector.cs` — storage bus/media/health mapping, partition-style detection, and ATA SMART temperature parsing.
- Adapted implementation in this repository: `agents/windows/MarcoHardwareHelpers.cs`
- License: MIT

MIT License

Copyright (c) 2026 djlactose

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.

## Windows Inventory Lite

- Project: https://github.com/didimozg/windows-inventory-lite
- License reviewed: MIT
- No source code from this project has been copied into the current implementation. It remains a reference for Windows endpoint enrollment, inventory reporting, and AD synchronization patterns; any future source reuse must be recorded here before it is committed.
