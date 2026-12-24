# Benchmark results

These are the widely used PHP routers, compared on one shared route table of 235 routes. League Route and Slim match with FastRoute, so the FastRoute columns stand for them too. The numbers describe this table, these workloads and this machine; they do not rank routers in general.

PHP 8.5.13, AMD Ryzen 5 5500U with Radeon Graphics; median of 5 processes, each the median of 100 timed batches of up to 200 calls. Times are nanoseconds per dispatch; lower is better, the fastest in each row is bold.

- Klein and bramus/router can only run a callback, so each route gets a trivial one. Klein also keeps scanning the remaining routes after a match, which is its default. Klein, Aura.Router and pecee also build their request object (and Klein a response) as their API requires; the request is reused while the URL is unchanged.
- AltoRouter and bramus/router cannot tell a wrong method from an unknown path, so their 405 cell is a dash.

## opcache off

| scenario | Sagitta (compiled file) | Sagitta (in memory) | FastRoute (GroupCount) | FastRoute (MarkBased) | Symfony (compiled matcher) | AltoRouter | Aura.Router | Klein | bramus/router | pecee/simple-router |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| static, first route | 82 | **78** | 135 | 136 | 771 | 491 | 6767 | 300871 | 1536 | 2869 |
| static, last route | 81 | **76** | 136 | 137 | 789 | 86376 | 795379 | 771118 | 32880 | 382879 |
| dynamic, first route | **394** | 397 | 558 | 653 | 1464 | 2104 | 10802 | 787061 | 2174 | 5944 |
| dynamic, own first segment | **293** | 303 | 557 | 653 | 1457 | 4461 | 29015 | 313189 | 4087 | 11629 |
| dynamic, middle | **404** | 416 | 907 | 694 | 1483 | 43343 | 392380 | 773456 | 18567 | 185262 |
| dynamic, three params | **554** | 573 | 952 | 979 | 1645 | 45269 | 394871 | 788233 | 19520 | 186709 |
| dynamic, last route | **401** | 414 | 1277 | 942 | 1497 | 86179 | 794222 | 762774 | 32547 | 381536 |
| catch-all | **450** | 454 | 1261 | 948 | 1521 | 84705 | 779383 | 749473 | 32120 | 375916 |
| 404 | 869 | **828** | 3129 | 1944 | 1481 | 85399 | 794164 | 727392 | 32301 | 382710 |
| 405 | 578 | **556** | 2897 | 1787 | 1950 | — | 791121 | 299817 | — | 381584 |

## opcache on

| scenario | Sagitta (compiled file) | Sagitta (in memory) | FastRoute (GroupCount) | FastRoute (MarkBased) | Symfony (compiled matcher) | AltoRouter | Aura.Router | Klein | bramus/router | pecee/simple-router |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| static, first route | **56** | 67 | 109 | 111 | 661 | 381 | 6544 | 247451 | 1471 | 2716 |
| static, last route | **51** | 62 | 103 | 102 | 687 | 80022 | 757686 | 614673 | 32243 | 364951 |
| dynamic, first route | **317** | 378 | 455 | 512 | 1299 | 1951 | 10405 | 637443 | 2071 | 5635 |
| dynamic, own first segment | **232** | 297 | 459 | 517 | 1286 | 3943 | 27718 | 261803 | 3919 | 10910 |
| dynamic, middle | **332** | 396 | 689 | 572 | 1328 | 39530 | 373688 | 633792 | 18143 | 177229 |
| dynamic, three params | **472** | 556 | 738 | 712 | 1454 | 42931 | 378917 | 644013 | 18999 | 181044 |
| dynamic, last route | **329** | 396 | 946 | 697 | 1349 | 81287 | 753071 | 616788 | 32164 | 365177 |
| catch-all | **376** | 447 | 923 | 707 | 1365 | 79043 | 738016 | 606428 | 31197 | 358203 |
| 404 | **617** | 820 | 2247 | 1320 | 1424 | 80923 | 752518 | 593752 | 31501 | 360117 |
| 405 | **320** | 528 | 2013 | 1141 | 1841 | — | 751754 | 248034 | — | 358159 |

## opcache + JIT

| scenario | Sagitta (compiled file) | Sagitta (in memory) | FastRoute (GroupCount) | FastRoute (MarkBased) | Symfony (compiled matcher) | AltoRouter | Aura.Router | Klein | bramus/router | pecee/simple-router |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| static, first route | **20** | 61 | 78 | 66 | 312 | 207 | 5397 | 111574 | 1033 | 1946 |
| static, last route | **18** | 57 | 75 | 61 | 344 | 50809 | 588521 | 208910 | 24180 | 253906 |
| dynamic, first route | **192** | 369 | 308 | 363 | 804 | 1299 | 8416 | 228654 | 1487 | 3900 |
| dynamic, own first segment | **240** | 287 | 306 | 365 | 788 | 2446 | 21714 | 124306 | 2879 | 7186 |
| dynamic, middle | **206** | 394 | 489 | 399 | 835 | 24830 | 291933 | 223367 | 13613 | 121780 |
| dynamic, three params | **433** | 556 | 524 | 529 | 910 | 27111 | 295100 | 236455 | 14304 | 124998 |
| dynamic, last route | **275** | 399 | 711 | 509 | 838 | 50997 | 589844 | 210760 | 24248 | 254577 |
| catch-all | **316** | 436 | 697 | 516 | 853 | 49895 | 578063 | 207975 | 23639 | 251189 |
| 404 | **296** | 822 | 1653 | 917 | 1130 | 51577 | 587281 | 200226 | 24034 | 250764 |
| 405 | **148** | 516 | 1436 | 763 | 1365 | — | 586279 | 110779 | — | 249565 |

## Mixed traffic

Every route of a table requested with three random-valued URLs, shuffled with a fixed seed; nanoseconds per dispatch, median of 5 processes. Here the URL changes on every call, so request objects are rebuilt each time. A router is dropped from a table when one pass over its requests takes more than 2 seconds or when its own matching resolves a request to the wrong route (the reason is listed below that config's table).

### opcache off

| table | Sagitta (compiled file) | Sagitta (in memory) | FastRoute (GroupCount) | FastRoute (MarkBased) | Symfony (compiled matcher) | AltoRouter | Aura.Router | Klein | bramus/router | pecee/simple-router |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 24 routes | 394 | **388** | 566 | 594 | 1549 | 8173 | 50649 | 92713 | 4823 | 31147 |
| 235 routes | **325** | 328 | 667 | 599 | 1755 | 32738 | 410608 | 750212 | 13732 | 197304 |
| 1000 routes | **504** | 513 | 3294 | 2020 | 2294 | 309295 | — | — | 82486 | — |

Aura.Router omitted on 1000 routes: one pass over 3000 requests took 5.5 s.

Klein omitted on 1000 routes: one pass over 3000 requests took 5.4 s.

pecee/simple-router omitted on 1000 routes: it answered GET /alpha-delta with the handler of r0.2, not r78.0.

### opcache on

| table | Sagitta (compiled file) | Sagitta (in memory) | FastRoute (GroupCount) | FastRoute (MarkBased) | Symfony (compiled matcher) | AltoRouter | Aura.Router | Klein | bramus/router | pecee/simple-router |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 24 routes | **337** | 388 | 471 | 502 | 1372 | 7421 | 48306 | 78532 | 4514 | 29731 |
| 235 routes | **276** | 325 | 528 | 476 | 1524 | 29363 | 392373 | 602662 | 12806 | 188599 |
| 1000 routes | **468** | 502 | 2370 | 1295 | 2056 | 283612 | — | — | 81379 | — |

Aura.Router omitted on 1000 routes: one pass over 3000 requests took 5.4 s.

Klein omitted on 1000 routes: one pass over 3000 requests took 4.4 s.

pecee/simple-router omitted on 1000 routes: it answered GET /alpha-delta with the handler of r0.2, not r78.0.

### opcache + JIT

| table | Sagitta (compiled file) | Sagitta (in memory) | FastRoute (GroupCount) | FastRoute (MarkBased) | Symfony (compiled matcher) | AltoRouter | Aura.Router | Klein | bramus/router | pecee/simple-router |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| 24 routes | **283** | 362 | 326 | 355 | 749 | 4827 | 37441 | 41312 | 3464 | 19544 |
| 235 routes | **241** | 299 | 383 | 321 | 880 | 17931 | 303362 | 211754 | 9926 | 133281 |
| 1000 routes | 495 | **480** | 2020 | 1070 | 1443 | 191281 | — | 595524 | 64978 | — |

Aura.Router omitted on 1000 routes: one pass over 3000 requests took 4.2 s.

pecee/simple-router omitted on 1000 routes: it answered GET /alpha-delta with the handler of r0.2, not r78.0.

## Setup time

Median of five runs in one process (autoloading excluded; opcache is per-process here, so load is a warm re-read). Build is route table to ready router, including writing the cache file where the router has one; load reads that file back.

### opcache off

| router | build (ms) | load from file (µs) |
|---|---:|---:|
| Sagitta (compiled file) | 4.48 | 1383.6 |
| Sagitta (in memory) | 3.69 | n/a |
| FastRoute (GroupCount) | 0.81 | 227.7 |
| FastRoute (MarkBased) | 0.81 | 216.8 |
| Symfony (compiled matcher) | 5.79 | 750.6 |
| AltoRouter | 0.19 | n/a |
| Aura.Router | 0.40 | n/a |
| Klein | 0.62 | n/a |
| bramus/router | 0.39 | n/a |
| pecee/simple-router | 0.54 | n/a |

### opcache on

| router | build (ms) | load from file (µs) |
|---|---:|---:|
| Sagitta (compiled file) | 5.75 | 0.4 |
| Sagitta (in memory) | 3.54 | n/a |
| FastRoute (GroupCount) | 0.77 | 2.2 |
| FastRoute (MarkBased) | 0.78 | 2.1 |
| Symfony (compiled matcher) | 5.52 | 1.1 |
| AltoRouter | 0.18 | n/a |
| Aura.Router | 0.39 | n/a |
| Klein | 0.61 | n/a |
| bramus/router | 0.37 | n/a |
| pecee/simple-router | 0.54 | n/a |

### opcache + JIT

| router | build (ms) | load from file (µs) |
|---|---:|---:|
| Sagitta (compiled file) | 6.05 | 0.4 |
| Sagitta (in memory) | 3.48 | n/a |
| FastRoute (GroupCount) | 0.59 | 2.1 |
| FastRoute (MarkBased) | 0.61 | 2.1 |
| Symfony (compiled matcher) | 4.64 | 1.2 |
| AltoRouter | 0.23 | n/a |
| Aura.Router | 0.44 | n/a |
| Klein | 0.49 | n/a |
| bramus/router | 0.40 | n/a |
| pecee/simple-router | 0.52 | n/a |
