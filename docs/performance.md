# HTTP performance

[Quick start](../README.md) · [Transport](transport.md) · [Streaming](streaming.md)

On a local HTTP server, SDK Client took less time than Guzzle for the two JSON sizes, the JSON POST and requests with middleware in the warm run below. With 10 ms of server delay the small GET differed by less than 1%. Guzzle used less PHP memory for streamed reads and completed the 8 MiB downloads sooner.

## Warm calls with OPcache

Medians per call using one client. Each middleware adds a request header and a response header. The memory columns show the extra PHP peak during the batch.

| Scenario | SDK Client | Guzzle 7.19.1 | SDK Client peak | Guzzle peak |
| --- | ---: | ---: | ---: | ---: |
| GET · 49 B | 87.74 µs | 119.71 µs | 16.39 KiB | 16.27 KiB |
| POST JSON | 95.18 µs | 142.45 µs | 16.39 KiB | 23.69 KiB |
| GET · 350,000 B | 331.89 µs | 368.56 µs | 1035.99 KiB | 1035.87 KiB |
| GET · one middleware | 91.83 µs | 127.94 µs | 16.66 KiB | 16.54 KiB |
| GET · three middlewares | 94.24 µs | 134.16 µs | 17.21 KiB | 18.44 KiB |
| GET · 10 ms server delay | 10.375 ms | 10.412 ms | 16.39 KiB | 16.27 KiB |
| Read 1,000 NDJSON records | 421.32 µs | 429.99 µs | 37.48 KiB | 24.25 KiB |
| Read 1,000 server-sent events | 515.52 µs | 535.83 µs | 37.58 KiB | 24.38 KiB |
| Read 1,000 CSV rows | 409.87 µs | 426.91 µs | 43.77 KiB | 36.02 KiB |
| Send 1,000 CSV rows | 395.14 µs | 492.68 µs | 16.56 KiB | 28.69 KiB |
| 8 MiB · save vs sink | 4.973 ms | 3.546 ms | 65.88 KiB | 32.47 KiB |
| 8 MiB · save vs stream copy | 4.973 ms | 4.380 ms | 65.88 KiB | 37.70 KiB |

The 350 kB JSON contained one long string. The 1 MiB buffer kept the response in memory. SDK Client took less time in 10 of 12 processes by median paired difference. For large documents containing thousands of objects, decoding can dominate the result.

Both clients used the same SDK Client record readers and CSV writer. The upload included encoding, sending the rows and decoding the server's JSON reply. The server checked the CSV bytes. For a live response, each client opened a separate connection. The differences in stream processing times varied across runs.

Both download rows reuse the same SDK Client measurement. Guzzle's `sink` writes directly to a file and reused the connection. The other Guzzle run copied a live stream with the same PSR-7 copy routine as SDK Client. Each file was checked for length and content outside the timer.

## First use and alternating clients

A GET returns 49 bytes of JSON. First use includes Composer autoloading, construction, the first connection and decoding. The PHP interpreter is already running. With OPcache on, compiled code is already available. Alternating calls switch between two warmed clients with distinct headers on the same origin. Each response was checked against the expected client.

| GET | OPcache | SDK Client | Guzzle | SDK Client peak | Guzzle peak |
| --- | --- | ---: | ---: | ---: | ---: |
| First call | On | 327.88 µs | 466.48 µs | 34.80 KiB | 39.48 KiB |
| Warm | On | 87.74 µs | 119.71 µs | 16.39 KiB | 16.27 KiB |
| Alternating | On | 86.34 µs | 119.94 µs | 16.39 KiB | 16.27 KiB |
| First call | Off | 2.302 ms | 5.801 ms | 766.72 KiB | 2007.72 KiB |
| Warm | Off | 89.68 µs | 123.69 µs | 16.38 KiB | 16.25 KiB |
| Alternating | Off | 92.19 µs | 124.10 µs | 16.38 KiB | 16.25 KiB |

Warm client CPU time for the small GET with OPcache was 62.53 µs for SDK Client and 90.86 µs for Guzzle. CPU time includes user and system time in the client process. Elapsed time also includes waiting for the server.

## Time to the first decoded record

The server sent one record, waited 20 ms and sent the second. Both clients delivered the first record during the pause. Results are for one warm client with OPcache.

| Format | SDK Client first | Guzzle first | SDK Client total | Guzzle total |
| --- | ---: | ---: | ---: | ---: |
| NDJSON | 301.68 µs | 344.08 µs | 20.499 ms | 20.528 ms |
| SSE | 304.90 µs | 330.83 µs | 20.494 ms | 20.514 ms |
| CSV | 287.69 µs | 346.48 µs | 20.469 ms | 20.488 ms |

## Choosing the buffer size

The native transport uses [a temporary stream](streaming.md#choose-how-to-receive-the-body). At 1 MiB it moves buffered bytes to a temporary file. The threshold applies to stored response bytes. It neither reserves 1 MiB on each call nor limits the decoded PHP value.

A separate test varied only the SDK Client threshold from 128 KiB to 4 MiB. The table shows warm calls with OPcache, 28 blocks per case and temporary files on tmpfs. The first two rows use exactly the same number of bytes.

| JSON | Previous 128 KiB | Current 1 MiB | Previous peak | Current peak |
| --- | ---: | ---: | ---: | ---: |
| 350 kB · one string | 426.59 µs | 339.90 µs | 700.23 KiB | 1035.98 KiB |
| 350 kB · 5,000 objects | 2.470 ms | 2.384 ms | 3641.31 KiB | 3977.06 KiB |
| 768 KiB · one string | 770.36 µs | 588.56 µs | 1556.23 KiB | 2319.98 KiB |
| 2,044 KiB · one string | 3.170 ms | 3.207 ms | 4108.27 KiB | 4108.27 KiB |

The 1 MiB setting avoided file I/O for the 768 KiB response. A 2 MiB threshold helped at 1.5 MiB but took longer than 128 KiB in all 28 blocks at 2,044 KiB and used about 2 MiB more PHP memory. The selected threshold balances those workloads. Differences between independent runs include scheduling and storage effects.

## Test conditions

- 23 December 2026, SDK Client 0.2.0, Guzzle 7.19.1, guzzlehttp/psr7 2.13.8, PHP 8.4.28, libcurl 8.14.1 and JIT disabled.
- The two clients used separate production Composer installations in Docker Linux. Requests ran sequentially over HTTP/1.1 on loopback with fixed responses, no TLS and no external network. The server and client used separate logical CPUs.
- The main comparison included 150,576 timed calls in 4,128 samples. Twelve processes per OPcache setting. Each process ran four paired blocks per scenario, or two for delayed responses and files. Client order was balanced. Warm batches contained 2 to 96 requests after warm-up.
- The additional CSV upload test used six processes per OPcache setting, six blocks per process and a third control with the previous writer. The table shows the two clients using the current writer.
- Elapsed time uses `hrtime()`. CPU uses `getrusage()`. PHP peak memory is the increase above the start of each phase, measured with `memory_get_peak_usage(false)` after resetting the peak. Download batches use the highest individual peak. Native libcurl allocations, OS buffers, temporary files and shared OPcache memory are outside that measurement.

These figures describe local client overhead. Network latency, TLS, concurrency, storage and application work can change the ranking.
