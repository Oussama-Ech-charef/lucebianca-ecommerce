import type { InputHTMLAttributes, TextareaHTMLAttributes } from "react";

type FloatingInputProps = Omit<InputHTMLAttributes<HTMLInputElement>, "placeholder"> & {
  id: string;
  label: string;
  containerClassName?: string;
  labelClassName?: string;
  error?: boolean;
};

export function FloatingInput({
  id,
  label,
  className = "",
  containerClassName = "",
  labelClassName = "",
  error = false,
  ...props
}: FloatingInputProps) {
  return (
    <div className={`floating-field ${containerClassName}`}>
      <input
        {...props}
        id={id}
        placeholder=" "
        className={`floating-input ${error ? "floating-input--error" : ""} ${className}`}
      />
      <label htmlFor={id} className={`floating-label ${labelClassName}`}>
        {label}
      </label>
    </div>
  );
}

type FloatingTextareaProps = Omit<TextareaHTMLAttributes<HTMLTextAreaElement>, "placeholder"> & {
  id: string;
  label: string;
  containerClassName?: string;
  labelClassName?: string;
  error?: boolean;
};

export function FloatingTextarea({
  id,
  label,
  className = "",
  containerClassName = "",
  labelClassName = "",
  error = false,
  ...props
}: FloatingTextareaProps) {
  return (
    <div className={`floating-field ${containerClassName}`}>
      <textarea
        {...props}
        id={id}
        placeholder=" "
        className={`floating-input ${error ? "floating-input--error" : ""} ${className}`}
      />
      <label
        htmlFor={id}
        className={`floating-label floating-label--textarea ${labelClassName}`}
      >
        {label}
      </label>
    </div>
  );
}
