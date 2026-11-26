import { afterEach, describe, expect, it, vi } from "vitest"

import { fetchStorefrontDeliveryQuote } from "../lib/api"

afterEach(() => vi.unstubAllGlobals())

describe("fetchStorefrontDeliveryQuote", () => {
  it("sends the chosen area next to the address", async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200, json: async () => ({ data: { deliverable: true, fee: 150, area: "Latifabad" } }) })
    vi.stubGlobal("fetch", fetchMock)
    await fetchStorefrontDeliveryQuote("kitchen", "Qasimabad Road, Latifabad", "Latifabad")
    expect(JSON.parse(fetchMock.mock.calls[0][1].body)).toEqual({ delivery_address: "Qasimabad Road, Latifabad", area: "Latifabad" })
  })
})
