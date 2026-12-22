/** Datos completos del formato de afiliación (todos obligatorios según Gerencia). */
export const completeProfile = {
  document_issue_place: "Cali", document_issue_date: "2008-01-10", birth_city: "Cali",
  birth_country: "Colombia", residence_country: "Colombia", gender: "F", marital_status: "soltero",
  children_count: 0, dependents_count: 0, education_level: "bachillerato", city: "Cali",
  housing_type: "familiar", residence_time: "2 años", stratum: "3", instagram: "No tiene",
  contract_term: "indefinido", employer_tax_id: "900", is_independent: "no", monthly_income: 2000000,
  admission_fee: 0, mandatory_contribution_pct: 5, programmed_savings: 0,
  savings_beneficiaries: [{ name: "Beneficiario", document: "1", relationship: "Madre", percentage: 100 }],
};
export const completeAffiliation = (extra = {}) => ({
  email: "persona@example.com", phone: "3000000000", birth_date: "1990-05-04",
  address: "Calle 1", job_title: "Auxiliar", profile: completeProfile, ...extra,
});
export const completeAssociate = (extra = {}) => ({
  email: "persona@example.com", phone: "3000000000", birthDate: "1990-05-04",
  address: "Calle 1", jobTitle: "Auxiliar", profile: completeProfile, ...extra,
});
