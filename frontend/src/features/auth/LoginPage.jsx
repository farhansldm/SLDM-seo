import { useMemo, useState } from "react";
import { Eye, EyeOff, LockKeyhole, ShieldCheck } from "lucide-react";
import { Navigate, useLocation, useNavigate } from "react-router-dom";

import { Alert, Button, IconButton, Input } from "../../components/ui/index.js";
import { LemonBoardLogo } from "../../components/ui/LemonBoardLogo.tsx";
import { LoginRequestSchema } from "../../shared/schemas/auth.schema.ts";
import { useAuth } from "./AuthProvider.jsx";

const initialLogin = { email: "", password: "" };

function friendlyAuthError(message = "") {
  const normalized = String(message).toLowerCase();
  if (normalized.includes("rate limit") || normalized.includes("too many")) {
    return { title: "Too many attempts", message: "Login temporarily locked after repeated failures. Wait 15 minutes before trying again." };
  }
  if (normalized.includes("invalid") || normalized.includes("credentials")) {
    return { title: "Email or password is incorrect", message: "Check your workspace email and password and try again." };
  }
  if (normalized.includes("disabled") || normalized.includes("deactivated")) {
    return { title: "Account disabled", message: "Your account is currently deactivated. Contact a workspace administrator." };
  }
  if (normalized.includes("expired") || normalized.includes("session")) {
    return { title: "Your session ended", message: "Sign in again to continue securely." };
  }
  if (normalized.includes("unable to reach") || normalized.includes("network")) {
    return { title: "Authentication service unavailable", message: "Check your connection and try again." };
  }
  return { title: "Sign in failed", message: message || "Try again in a moment." };
}

export function LoginPage() {
  const [loginForm, setLoginForm] = useState(initialLogin);
  const [showPassword, setShowPassword] = useState(false);
  /** @type {[Record<string, string>, Function]} */
  const [errors, setErrors] = useState({});
  const [error, setError] = useState("");
  const [isSubmitting, setIsSubmitting] = useState(false);
  const { authError, isAuthenticated, signIn } = useAuth();
  const navigate = useNavigate();
  const location = useLocation();
  const returnTo = location.state?.from?.pathname ?? "/";

  const presentedError = useMemo(() => friendlyAuthError(error || authError), [authError, error]);

  if (isAuthenticated) return <Navigate replace to={returnTo} />;

  /** @param {import("react").FormEvent<HTMLFormElement>} event */
  async function handleSubmit(event) {
    event.preventDefault();
    setError("");
    const nextErrors = /** @type {Record<string, string>} */ ({});
    const parsed = LoginRequestSchema.safeParse(loginForm);
    if (!parsed.success) {
      for (const issue of parsed.error.issues) {
        const key = String(issue.path[0] ?? "");
        if (key === "email") nextErrors.email = "Enter a valid workspace email address.";
        if (key === "password") nextErrors.password = "Enter your password.";
      }
      setErrors(nextErrors);
      return;
    }
    setErrors({});
    setIsSubmitting(true);
    try {
      await signIn(parsed.data);
      navigate(returnTo, { replace: true });
    } catch (authRequestError) {
      setError(authRequestError instanceof Error ? authRequestError.message : "Sign in failed");
    } finally {
      setIsSubmitting(false);
    }
  }

  return (
    <main className="auth-page">
      <section className="auth-panel" aria-label="Authentication">
        <div className="auth-copy">
          <div className="auth-brand"><LemonBoardLogo size={42} tone="dark" /></div>
          <div>
            <span className="auth-eyebrow">SEO operations workspace</span>
            <h1>Turn search data into accountable work.</h1>
            <p>Manage projects, technical crawls, deterministic keyword metrics, and self-learning SEO delivery from one workspace.</p>
          </div>
          <ul>
            <li><ShieldCheck size={17} /> Role-based workspace access (`admin`, `seo_lead`, `analyst`, `content_writer`)</li>
            <li><LockKeyhole size={17} /> Self-hosted JWT + HttpOnly refresh token security</li>
          </ul>
        </div>

        <form className="auth-form" noValidate onSubmit={handleSubmit}>
          <div className="auth-heading">
            <span>Welcome back</span>
            <h2>Sign in to LemonBoard</h2>
            <p>Use your company workspace credentials. New team members are invited by a workspace administrator.</p>
          </div>

          <Input
            autoComplete="email"
            error={errors.email}
            label="Email address"
            onChange={(/** @type {import("react").ChangeEvent<HTMLInputElement>} */ event) => setLoginForm({ ...loginForm, email: event.target.value })}
            required
            type="email"
            value={loginForm.email}
          />

          <div className="password-field">
            <Input
              autoComplete="current-password"
              error={errors.password}
              label="Password"
              onChange={(/** @type {import("react").ChangeEvent<HTMLInputElement>} */ event) => setLoginForm({ ...loginForm, password: event.target.value })}
              required
              type={showPassword ? "text" : "password"}
              value={loginForm.password}
            />
            <IconButton
              aria-label={showPassword ? "Hide password" : "Show password"}
              className="password-toggle"
              icon={showPassword ? EyeOff : Eye}
              label={showPassword ? "Hide password" : "Show password"}
              onClick={() => setShowPassword((value) => !value)}
              variant="ghost"
            />
          </div>

          {error || authError ? <Alert tone="error" title={presentedError.title}>{presentedError.message}</Alert> : null}
          <Button disabled={isSubmitting} size="lg" type="submit">{isSubmitting ? "Signing in..." : "Sign in"}</Button>
        </form>
      </section>
    </main>
  );
}
