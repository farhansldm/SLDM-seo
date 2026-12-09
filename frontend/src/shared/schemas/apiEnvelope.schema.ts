import { z } from "zod";

export const ApiErrorSchema = z.object({
  code: z.string(),
  message: z.string(),
  details: z.record(z.string(), z.unknown()).optional(),
});

export function createApiEnvelopeSchema<T extends z.ZodTypeAny>(dataSchema: T) {
  return z.object({
    ok: z.boolean(),
    requestId: z.string(),
    data: dataSchema.nullable(),
    error: ApiErrorSchema.nullable(),
  });
}

export const HealthDataSchema = z.object({
  status: z.string(),
  db: z.string().optional(),
  phase: z.number().optional(),
  runtime: z.string().optional(),
  timestamp: z.string(),
});

export type ApiErrorPayload = z.infer<typeof ApiErrorSchema>;
export type HealthData = z.infer<typeof HealthDataSchema>;
