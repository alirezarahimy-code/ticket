// The versioned working-time policies are editable in the PWA through the generic forms.
import { describe, expect, it } from "vitest"
import { resourceDef } from "./resources"

describe("versioned working-time policy resources", () => {
  it("registers the three tables", () => {
    for (const name of ["work-policies", "work-policy-versions", "work-policy-assignments"]) {
      expect(resourceDef(name)?.name).toBe(name)
    }
  })

  it("edits the weekdays of a version as child rows and never sends status or version_no", () => {
    const def = resourceDef("work-policy-versions")!
    const days = def.fields.find((f) => f.key === "days")!
    expect(days.type).toBe("children")
    expect(days.children?.map((c) => c.key)).toEqual(["weekday", "shift_id"])
    for (const key of ["status", "version_no"]) {
      const field = def.fields.find((f) => f.key === key)!
      expect(field.list).toBe(true) // visible as a column
      expect(field.show?.({})).toBe(false) // and hidden from the form payload
    }
  })

  it("assigns a version, not a work pattern", () => {
    const def = resourceDef("work-policy-assignments")!
    const version = def.fields.find((f) => f.key === "work_policy_version_id")!
    expect(version.ref).toBe("work-policy-versions")
    expect(def.fields.some((f) => f.key === "work_pattern_id")).toBe(false)
  })
})
