import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { normalizeCustomerPhone, customerPhoneValid } from "../app/customer-phone.mjs";

const cases = JSON.parse(readFileSync(new URL("../../backend/tests/customer-phone-cases.json", import.meta.url), "utf8"));

test("Customer, reservation and voucher phone inputs accept canonical Indonesian/international numbers", () => {
  for (const [input, expected] of cases.valid) {
    assert.equal(customerPhoneValid(input), true, input);
    assert.equal(normalizeCustomerPhone(input), expected);
  }
});

test("Unprefixed foreign numbers, invalid Indonesian prefixes and malformed phones are rejected", () => {
  for (const input of cases.invalid.filter(value => typeof value === "string")) {
    assert.equal(customerPhoneValid(input), false, input);
  }
});
