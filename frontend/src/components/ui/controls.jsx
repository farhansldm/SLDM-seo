import { forwardRef, useId } from "react";

/** @param {...(string | false | null | undefined)} values */
function cx(...values) {
  return values.filter(Boolean).join(" ");
}

/** @type {import("react").ForwardRefExoticComponent<any>} */
export const Button = forwardRef(function Button(
  /** @type {any} */ { children, className = "", icon: Icon = null, variant = "primary", size = "md", type = "button", ...props },
  /** @type {any} */ ref,
) {
  return (
    <button className={cx("ui-button", `ui-button--${variant}`, `ui-button--${size}`, className)} ref={ref} type={type} {...props}>
      {Icon ? <Icon aria-hidden="true" size={size === "sm" ? 15 : 17} /> : null}
      <span>{children}</span>
    </button>
  );
});

/** @type {import("react").ForwardRefExoticComponent<any>} */
export const IconButton = forwardRef(function IconButton(
  /** @type {any} */ { className = "", icon: Icon, label, size = "md", variant = "ghost", ...props },
  /** @type {any} */ ref,
) {
  return (
    <button aria-label={label} className={cx("ui-icon-button", `ui-button--${variant}`, `ui-button--${size}`, className)} ref={ref} title={label} type="button" {...props}>
      <Icon aria-hidden="true" size={size === "sm" ? 15 : 18} />
    </button>
  );
});

/** @param {any} props */
function Field({ children, className = "", error = "", hint = "", id, label = "", required = false }) {
  return (
    <label className={cx("ui-field", Boolean(error) && "ui-field--invalid", className)} htmlFor={id}>
      {label ? <span className="ui-field__label">{label}{required ? <span aria-hidden="true"> *</span> : null}</span> : null}
      {children}
      {error ? <span className="ui-field__message" role="alert">{error}</span> : hint ? <span className="ui-field__hint">{hint}</span> : null}
    </label>
  );
}

/** @type {import("react").ForwardRefExoticComponent<any>} */
export const Input = forwardRef(function Input(
  /** @type {any} */ { className = "", error = "", hint = "", id: providedId = "", label = "", required = false, ...props },
  /** @type {any} */ ref,
) {
  const generatedId = useId();
  const id = providedId || generatedId;
  return <Field className={className} error={error} hint={hint} id={id} label={label} required={required}><input aria-invalid={Boolean(error)} className="ui-control" id={id} ref={ref} required={required} {...props} /></Field>;
});

/** @type {import("react").ForwardRefExoticComponent<any>} */
export const Select = forwardRef(function Select(
  /** @type {any} */ { children, className = "", error = "", hint = "", id: providedId = "", label = "", required = false, ...props },
  /** @type {any} */ ref,
) {
  const generatedId = useId();
  const id = providedId || generatedId;
  return <Field className={className} error={error} hint={hint} id={id} label={label} required={required}><select aria-invalid={Boolean(error)} className="ui-control" id={id} ref={ref} required={required} {...props}>{children}</select></Field>;
});

/** @type {import("react").ForwardRefExoticComponent<any>} */
export const Textarea = forwardRef(function Textarea(
  /** @type {any} */ { className = "", error = "", hint = "", id: providedId = "", label = "", required = false, ...props },
  /** @type {any} */ ref,
) {
  const generatedId = useId();
  const id = providedId || generatedId;
  return <Field className={className} error={error} hint={hint} id={id} label={label} required={required}><textarea aria-invalid={Boolean(error)} className="ui-control ui-control--textarea" id={id} ref={ref} required={required} {...props} /></Field>;
});

/** @param {any} props */
export function Checkbox({ checked, className = "", description = "", label, onChange, ...props }) {
  return <label className={cx("ui-check", className)}><input checked={checked} onChange={onChange} type="checkbox" {...props} /><span><strong>{label}</strong>{description ? <small>{description}</small> : null}</span></label>;
}

/** @param {any} props */
export function Toggle({ checked, className = "", label, onChange, ...props }) {
  return <label className={cx("ui-toggle", className)}><span>{label}</span><input checked={checked} onChange={onChange} role="switch" type="checkbox" {...props} /><i aria-hidden="true" /></label>;
}
