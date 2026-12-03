"use client";

import { useState, type InputHTMLAttributes } from "react";

type PasswordInputProps = Omit<InputHTMLAttributes<HTMLInputElement>, "type"> & {
  label?: string;
  containerClassName?: string;
  labelClassName?: string;
  error?: boolean;
};

export default function PasswordInput({
  className = "",
  label,
  containerClassName = "",
  labelClassName = "",
  error = false,
  id,
  placeholder,
  ...props
}: PasswordInputProps) {
  const [visible, setVisible] = useState(false);

  if (label) {
    return (
      <div className={`floating-field ${containerClassName}`}>
        <input
          {...props}
          id={id}
          placeholder=" "
          type={visible ? "text" : "password"}
          className={`floating-input pr-10 ${error ? "floating-input--error" : ""} ${className}`}
        />
        <label htmlFor={id} className={`floating-label ${labelClassName}`}>
          {label}
        </label>
        <button
          type="button"
          onClick={() => setVisible((prev) => !prev)}
          aria-label={visible ? "Hide password" : "Show password"}
          aria-pressed={visible}
          className="absolute inset-y-0 right-0 flex w-10 items-center justify-center rounded-r-md text-neutral-400 transition-colors hover:text-neutral-700 focus:outline-none focus-visible:text-neutral-900"
        >
          {visible ? <EyeOffIcon /> : <EyeIcon />}
        </button>
      </div>
    );
  }

  return (
    <div className={`relative ${containerClassName}`}>
      <input
        {...props}
        id={id}
        placeholder={placeholder}
        type={visible ? "text" : "password"}
        className={`${className} pr-10`}
      />
      <button
        type="button"
        onClick={() => setVisible((prev) => !prev)}
        aria-label={visible ? "Hide password" : "Show password"}
        aria-pressed={visible}
        className="absolute inset-y-0 right-0 flex w-10 items-center justify-center rounded-r-md text-neutral-400 transition-colors hover:text-neutral-700 focus:outline-none focus-visible:text-neutral-900"
      >
        {visible ? <EyeOffIcon /> : <EyeIcon />}
      </button>
    </div>
  );
}

function EyeIcon() {
  return (
    <svg
      className="h-4 w-4"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.75}
      aria-hidden="true"
    >
      <path
        d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <circle cx="12" cy="12" r="3" />
    </svg>
  );
}

function EyeOffIcon() {
  return (
    <svg
      className="h-4 w-4"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.75}
      aria-hidden="true"
    >
      <path
        d="M9.88 9.88a3 3 0 1 0 4.24 4.24"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <path
        d="M10.73 5.08A10.43 10.43 0 0 1 12 5c6.5 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <path
        d="M6.61 6.61A13.53 13.53 0 0 0 2 12s3.5 7 10 7a9.74 9.74 0 0 0 5.39-1.61"
        strokeLinecap="round"
        strokeLinejoin="round"
      />
      <line x1="2" y1="2" x2="22" y2="22" strokeLinecap="round" />
    </svg>
  );
}
