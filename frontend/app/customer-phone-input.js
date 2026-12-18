"use client";

import { useEffect, useId, useRef, useState } from "react";
import { customerPhoneHint, customerPhoneError, customerPhoneValid, normalizeCustomerPhone } from "./customer-phone.mjs";

export default function CustomerPhoneInput({ value, onChange, readOnly = false }) {
  const hintId = useId();
  const input = useRef(null);
  const [localValue, setLocalValue] = useState("");
  const current = value ?? localValue;
  useEffect(() => {
    input.current?.setCustomValidity(readOnly || customerPhoneValid(current) ? "" : customerPhoneError);
  }, [current, readOnly]);
  function update(next) {
    if (onChange) onChange(next);
    else setLocalValue(next);
  }
  return (
    <label>
      Nomor telepon (opsional)
      <input
        name="phone"
        ref={input}
        type="tel"
        autoComplete="tel"
        maxLength={40}
        placeholder="081234567890 atau +6581234567"
        aria-describedby={hintId}
        value={readOnly && customerPhoneValid(current) ? normalizeCustomerPhone(current) : current}
        readOnly={readOnly}
        onChange={(event) => {
          const next = event.target.value;
          event.target.setCustomValidity(customerPhoneValid(next) ? "" : customerPhoneError);
          update(next);
        }}
        onBlur={(event) => {
          if (!readOnly && customerPhoneValid(current)) {
            event.target.setCustomValidity("");
            update(normalizeCustomerPhone(current));
          }
        }}
      />
      <small id={hintId}>{customerPhoneHint}</small>
    </label>
  );
}
