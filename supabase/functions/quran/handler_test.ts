import { handleRequest } from "./handler.ts";

function equal(actual: unknown, expected: unknown) {
  if (JSON.stringify(actual) !== JSON.stringify(expected)) {
    throw new Error(
      `Expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`,
    );
  }
}

Deno.test("route and input validation precede upstream calls", async () => {
  const base = "https://example.test/functions/v1/quran/v1/";
  for (
    const [path, method, status] of [
      ["unexpected", "GET", 404],
      ["catalog", "POST", 405],
      ["catalog?lang=ar&lang=en", "GET", 400],
      // Tafsir left this function: Madar serves it from its own published data.
      ["tafsir?surah=2&ayah=287&resource=1", "GET", 404],
      ["recitation?surah=115&resource=1", "GET", 400],
      ["recitation?surah=2&ayah=0&resource=1", "GET", 400],
    ] as const
  ) {
    const response = await handleRequest(new Request(base + path, { method }));
    equal(response.status, status);
  }
});

Deno.test("guest reader gets approved reciters and audio, and no tafsir", async () => {
  const values = {
    QF_ENV: "prelive",
    QF_CLIENT_ID: "test",
    QF_CLIENT_SECRET: "test",
    QF_RECITER_IDS: "200",
    SUPABASE_URL: "https://database.test",
    SUPABASE_SERVICE_ROLE_KEY: "test",
  };
  const previous = Object.keys(values).map((key) =>
    [key, Deno.env.get(key)] as const
  );
  for (const [key, value] of Object.entries(values)) Deno.env.set(key, value);
  const fetchOriginal = globalThis.fetch;
  let tokenRequests = 0;
  let allowRequest = true;
  const paths: string[] = [];
  globalThis.fetch = (input) => {
    const url = new URL(String(input));
    const path = url.pathname;
    paths.push(path);
    if (path.endsWith("/take_quran_request")) {
      return Promise.resolve(Response.json(allowRequest));
    }
    if (path.endsWith("/oauth2/token")) {
      tokenRequests++;
      return Promise.resolve(
        Response.json({ access_token: "test", expires_in: 3600 }),
      );
    }
    if (path.endsWith("/chapters")) {
      return Promise.resolve(Response.json({
        chapters: [{ id: 1, verses_count: 7 }, { id: 2, verses_count: 286 }, {
          id: 114,
          verses_count: 6,
        }],
      }));
    }
    if (path.endsWith("/chapter_reciters")) {
      return Promise.resolve(Response.json({
        reciters: [{ id: 200, name: "Approved reader" }, {
          id: 201,
          name: "Other",
        }],
      }));
    }
    if (path.endsWith("/200/2")) {
      return Promise.resolve(Response.json({
        audio_file: {
          chapter_id: 2,
          audio_url: "https://audio.qurancdn.com/sample.mp3",
          duration: 120000,
          ...(url.searchParams.get("segments") === "true"
            ? {
              timestamps: [
                { verse_key: "2:1", timestamp_from: 0 },
                { verse_key: "2:4", timestamp_from: 18000 },
              ],
            }
            : {}),
        },
      }));
    }
    throw new Error("Unexpected upstream request: " + path);
  };
  try {
    const request = (path: string) =>
      handleRequest(new Request("https://example.test/quran/v1/" + path));
    const catalog = await request("catalog?lang=ar");
    equal(catalog.status, 200);
    equal(await catalog.json(), {
      chapters: [{ id: 1, verses: 7 }, { id: 2, verses: 286 }],
      tafsirs: [],
      reciters: [{ id: 200, name: "Approved reader" }],
      availability: {
        environment: "prelive",
        tafsir: "local",
        recitation: "ready",
      },
    });
    equal((await request("catalog?lang=ar")).status, 200);

    const tafsir = await request("tafsir?surah=2&ayah=4&resource=100");
    equal(tafsir.status, 404);
    equal(await tafsir.json(), { error: "tafsir_local_only" });

    equal(await (await request("recitation?surah=2&resource=200")).json(), {
      surah: 2,
      resource: 200,
      url: "https://audio.qurancdn.com/sample.mp3",
    });
    equal(
      await (await request("recitation?surah=2&resource=200&ayah=4")).json(),
      {
        surah: 2,
        resource: 200,
        url: "https://audio.qurancdn.com/sample.mp3",
        verse: "2:4",
        start_ms: 18000,
      },
    );
    equal(
      (await request("recitation?surah=2&resource=200&ayah=5")).status,
      404,
    );
    equal(
      await (await request("recitation?surah=2&resource=200&timings=1")).json(),
      {
        surah: 2,
        resource: 200,
        url: "https://audio.qurancdn.com/sample.mp3",
        starts: [["2:1", 0], ["2:4", 18000]],
      },
    );
    equal((await request("recitation?surah=114&resource=200")).status, 404);
    // The tafsir provider is never contacted, whatever the request.
    equal(paths.some((path) => path.includes("tafsir")), false);
    // One token per scope actually used: quran and audio.
    equal(tokenRequests, 2);
    allowRequest = false;
    const limited = await request("catalog");
    equal(limited.status, 429);
    equal(limited.headers.get("Retry-After"), "60");
  } finally {
    globalThis.fetch = fetchOriginal;
    for (const [key, value] of previous) {
      if (value === undefined) Deno.env.delete(key);
      else Deno.env.set(key, value);
    }
  }
});
