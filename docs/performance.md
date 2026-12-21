# HTTP performance

[Quick start](../README.md) · [Transport](transport.md) · [Streaming](streaming.md)

On a local HTTP server, SDK Client took less time for small JSON requests and for requests with middleware. Guzzle completed the large JSON response and both file transfers sooner in the warm runs. With a 10 ms server delay the difference was under 1%. Choose the scenario closest to your workload.

## Warm calls with OPcache

Medians per call with a single client. The memory columns show the extra PHP peak during a batch. Each middleware adds a request header and a response header.

| Scenario | SDK Client | Guzzle 7.19.1 | SDK Client peak | Guzzle peak |
| --- | ---: | ---: | ---: | ---: |
| GET · 49 B | 85.41 µs | 116.67 µs | 16.35 KiB | 16.27 KiB |
| POST JSON | 93.48 µs | 144.30 µs | 16.35 KiB | 23.69 KiB |
| GET · one middleware | 89.49 µs | 127.68 µs | 16.63 KiB | 16.54 KiB |
| GET · three middlewares | 91.54 µs | 139.88 µs | 17.17 KiB | 18.44 KiB |
| GET · 10 ms server delay | 10.421 ms | 10.508 ms | 16.35 KiB | 16.27 KiB |
| GET · 350,000 B | 455.54 µs | 343.05 µs | 700.20 KiB | 1035.87 KiB |
| 1,000 NDJSON records | 420.30 µs | 435.23 µs | 37.45 KiB | 24.25 KiB |
| 1,000 server-sent events | 522.12 µs | 527.79 µs | 37.54 KiB | 24.38 KiB |
| 1,000 CSV rows | 593.82 µs | 603.47 µs | 55.01 KiB | 56.05 KiB |
| 8 MiB · save vs sink | 4.473 ms | 3.258 ms | 65.84 KiB | 32.47 KiB |
| 8 MiB · save vs stream copy | 4.473 ms | 3.942 ms | 65.84 KiB | 37.70 KiB |

For the 350 kB response, SDK Client spills the body to a temporary file at 128 KiB. That saves PHP memory at a cost in time. The body contained one long string. Applications decoding thousands of objects have a different memory profile.

Both download rows reuse the same SDK Client measurement. Guzzle's `sink` writes to a file during the transfer. The other Guzzle run copies a live stream to a file using the same PSR-7 copy routine as SDK Client. In the connection checks, `sink` reused the connection. Each progressive request opened a new connection. Every file was checked for length and content outside the timer.

## First use and alternating clients

A GET returns 49 bytes of JSON. First use includes Composer autoloading, client setup, establishing the connection and decoding the first response. The PHP interpreter is already running. With OPcache on, compiled code is already available. Warm measurements reuse the client. Alternating calls switch between two warmed clients with distinct headers on the same origin. Each response was checked against the expected client.

| GET | OPcache | SDK Client | Guzzle | SDK Client peak | Guzzle peak |
| --- | --- | ---: | ---: | ---: | ---: |
| First call | On | 318.51 µs | 438.64 µs | 31.57 KiB | 39.48 KiB |
| Warm | On | 85.41 µs | 116.67 µs | 16.35 KiB | 16.27 KiB |
| Alternating | On | 84.83 µs | 117.24 µs | 16.35 KiB | 16.27 KiB |
| First call | Off | 2.127 ms | 5.761 ms | 729.55 KiB | 2007.72 KiB |
| Warm | Off | 86.64 µs | 120.71 µs | 16.34 KiB | 16.25 KiB |
| Alternating | Off | 85.47 µs | 121.79 µs | 16.34 KiB | 16.25 KiB |

Warm client CPU time for the small GET with OPcache was 61.54 µs for SDK Client and 92.61 µs for Guzzle. CPU time includes user and system time in the client process. Elapsed time also includes waiting for the server.

## Time to the first decoded record

In a separate test the server sent one record, waited 20 ms, then sent the second. Both clients delivered the first record during the pause. The results below are for a warm client with OPcache.

| Format | SDK Client first | Guzzle first | SDK Client total | Guzzle total |
| --- | ---: | ---: | ---: | ---: |
| NDJSON | 397.54 µs | 401.89 µs | 20.579 ms | 20.602 ms |
| SSE | 381.53 µs | 430.38 µs | 20.546 ms | 20.625 ms |
| CSV | 343.48 µs | 460.81 µs | 20.528 ms | 20.591 ms |

Guzzle supplied its own HTTP stream to the same record readers used by SDK Client. This keeps parsing work comparable. The differences in total time for 1,000 records varied across processes and were small relative to the spread of the measurements.

## Test conditions

- 21 December 2026, SDK Client 0.1.0, Guzzle 7.19.1, guzzlehttp/psr7 2.13.8, PHP 8.4.28, libcurl 8.14.1 and JIT disabled.
- Separate production Composer installations. Docker Linux, HTTP/1.1 over loopback, sequential requests, fixed responses, no TLS or external network. The server and client used separate logical CPUs.
- 150,576 timed calls in 4,128 samples. Twelve PHP processes per OPcache setting. Each process ran four paired blocks per scenario, or two for delayed responses and files. Client order was balanced. Warm batches contained 2 to 96 requests after warm-up.
- Elapsed time uses `hrtime()`. CPU uses `getrusage()`. PHP peak memory is the increase above the start of each phase, measured with `memory_get_peak_usage(false)` after resetting the peak. Download batches use the highest individual peak. Native libcurl allocations, OS buffers and shared OPcache memory are outside that measurement.

These figures describe local client overhead. Network latency, TLS, concurrency, storage and application work can change the ranking.
