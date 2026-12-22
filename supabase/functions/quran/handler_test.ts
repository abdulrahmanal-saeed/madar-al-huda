import { handleRequest, plainText } from "./handler.ts";

function equal(actual: unknown, expected: unknown) {
  if (JSON.stringify(actual) !== JSON.stringify(expected)) {
    throw new Error(
      `Expected ${JSON.stringify(expected)}, got ${JSON.stringify(actual)}`,
    );
  }
}

Deno.test("stored tafsir HTML becomes inert plain text", () => {
  equal(
    plainText("<p>One &amp; two</p><script>omit()</script><p>Three</p>"),
    "One & two\n\nThree",
  );
  equal(
    plainText("<div><p>سطر <b>أول</b></p><p>ثانٍ</p></div>"),
    "سطر أول\n\nثانٍ",
  );
});

Deno.test("route and input validation precede upstream calls", async () => {
  const base = "https://example.test/functions/v1/quran/v1/";
  for (
    const [path, method, status] of [
      ["unexpected", "GET", 404],
      ["catalog", "POST", 405],
      ["catalog?lang=ar&lang=en", "GET", 400],
      ["tafsir?surah=2&ayah=287&resource=1", "GET", 400],
      ["tafsir?surah=2&ayah=4", "GET", 400],
      ["recitation?surah=115&resource=1", "GET", 400],
      ["recitation?surah=2&ayah=0&resource=1", "GET", 400],
    ] as const
  ) {
    const response = await handleRequest(new Request(base + path, { method }));
    equal(response.status, status);
  }
});

Deno.test("the website may call the service from a browser", async () => {
  const url = "https://example.test/functions/v1/quran-dev/v1/mushaf";
  const site = "https://quran.abdulrahmanalsaeed.com";
  const asked = await handleRequest(new Request(url, { method: "OPTIONS" }));
  equal(asked.status, 204);
  equal(asked.headers.get("access-control-allow-origin"), site);
  equal(asked.headers.get("access-control-allow-methods"), "GET");
  equal(
    asked.headers.get("access-control-allow-headers"),
    "authorization, apikey",
  );
  // An answer the browser may not read would hide the reason from the reader.
  const refused = await handleRequest(new Request(url));
  equal(refused.status, 400);
  equal(refused.headers.get("access-control-allow-origin"), site);
});

Deno.test("older builds get tafsir from Madar, never from a tafsir provider", async () => {
  const values = {
    QF_ENV: "prelive",
    QF_CLIENT_ID: "test",
    QF_CLIENT_SECRET: "test",
    QF_RECITER_IDS: "200",
    SUPABASE_URL: "https://database.test",
    SUPABASE_SERVICE_ROLE_KEY: "test",
    MADAR_TAFSIR_ORIGIN: "https://madar.test",
    MADAR_TAFSIR_COMPAT: "1",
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
    paths.push(path + (url.search || ""));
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
    if (path === "/admin/" && url.searchParams.get("feed") === "tafsir") {
      const book = url.searchParams.get("book");
      const ayah = url.searchParams.get("ayah");
      if (book === "ar-ibn-kathir" && ayah === "2:4") {
        return Promise.resolve(Response.json({
          book,
          ayah,
          text: "<div><p>Example &amp; context</p></div>",
        }));
      }
      return Promise.resolve(
        Response.json({ error: "not_found" }, { status: 404 }),
      );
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
      tafsirs: [
        { id: 14, name: "Ibn Kathir", language: "arabic" },
        { id: 15, name: "Al-Tabari", language: "arabic" },
        { id: 169, name: "Ibn Kathir (English)", language: "english" },
      ],
      reciters: [{ id: 200, name: "Approved reader" }],
      availability: {
        environment: "prelive",
        tafsir: "ready",
        recitation: "ready",
      },
    });
    equal((await request("catalog?lang=ar")).status, 200);

    const tafsir = await request("tafsir?surah=2&ayah=4&resource=14");
    equal(tafsir.status, 200);
    equal(await tafsir.json(), {
      verse: "2:4",
      resource: 14,
      text: "Example & context",
    });
    // A repeated verse is served from the short cache, not another request.
    equal((await request("tafsir?surah=2&ayah=4&resource=14")).status, 200);

    equal((await request("tafsir?surah=1&ayah=4&resource=99")).status, 404);
    equal((await request("tafsir?surah=2&ayah=4&resource=15")).status, 404);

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
    equal(paths.some((path) => path.includes("tafsirs/")), false);
    equal(paths.some((path) => path.startsWith("/admin/")), true);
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

Deno.test("compatibility can be switched off cleanly", async () => {
  const previous = Deno.env.get("MADAR_TAFSIR_COMPAT");
  Deno.env.set("MADAR_TAFSIR_COMPAT", "0");
  const values = {
    QF_ENV: "prelive",
    QF_CLIENT_ID: "test",
    QF_CLIENT_SECRET: "test",
    SUPABASE_URL: "https://database.test",
    SUPABASE_SERVICE_ROLE_KEY: "test",
  };
  const previousEnv = Object.keys(values).map((key) =>
    [key, Deno.env.get(key)] as const
  );
  for (const [key, value] of Object.entries(values)) Deno.env.set(key, value);
  const fetchOriginal = globalThis.fetch;
  globalThis.fetch = (input) => {
    const url = new URL(String(input));
    if (url.pathname.endsWith("/take_quran_request")) {
      return Promise.resolve(Response.json(true));
    }
    if (url.pathname.endsWith("/oauth2/token")) {
      return Promise.resolve(
        Response.json({ access_token: "t", expires_in: 3600 }),
      );
    }
    if (url.pathname.endsWith("/chapters")) {
      return Promise.resolve(Response.json({
        chapters: [{ id: 1, verses_count: 7 }],
      }));
    }
    throw new Error("Unexpected upstream request");
  };
  try {
    const catalog = await handleRequest(
      new Request("https://example.test/quran/v1/catalog?lang=en"),
    );
    const body = await catalog.json();
    equal(body.tafsirs, []);
    equal(body.availability.tafsir, "local");
    const tafsir = await handleRequest(
      new Request(
        "https://example.test/quran/v1/tafsir?surah=1&ayah=1&resource=14",
      ),
    );
    equal(tafsir.status, 404);
    equal(await tafsir.json(), { error: "tafsir_local_only" });
  } finally {
    globalThis.fetch = fetchOriginal;
    if (previous === undefined) Deno.env.delete("MADAR_TAFSIR_COMPAT");
    else Deno.env.set("MADAR_TAFSIR_COMPAT", previous);
    for (const [key, value] of previousEnv) {
      if (value === undefined) Deno.env.delete(key);
      else Deno.env.set(key, value);
    }
  }
});
