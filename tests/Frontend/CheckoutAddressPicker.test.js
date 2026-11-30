import { flushPromises, shallowMount } from "@vue/test-utils";
import { router } from "@inertiajs/vue3";
import axios from "axios";
import { reactive } from "vue";
import { afterEach, beforeEach, expect, it, vi } from "vitest";
import Checkout from "../../resources/js/frontend/Pages/Checkout/Index.vue";

vi.mock("@inertiajs/vue3", async (importOriginal) => ({
    ...(await importOriginal()),
    useForm: (data) => reactive({ ...data, errors: {} }),
}));

const alternate = { id: "alternate", name: "Alternate", phone: "123", address: "Second Street", can_customer_manage: true };
const featured = { id: "default", name: "Featured", phone: "456", address: "First Street", is_featured: true };
let wrapper;

function render(addresses = [alternate, featured]) {
    wrapper = shallowMount(Checkout, {
        props: { addresses },
        global: { renderStubDefaultSlot: true },
    });
    const dialog = wrapper.get("dialog");
    dialog.element.showModal = () => dialog.element.setAttribute("open", "");
    dialog.element.close = () => dialog.element.removeAttribute("open");
    return dialog;
}

function summary() {
    return wrapper.get("card-stub.order-1").text();
}

function expectQuote(id) {
    expect(axios.get).toHaveBeenLastCalledWith("/frontend.checkout.shipping-costs", {
        params: { address_id: id, cart_item_ids: null },
    });
}

beforeEach(() => {
    vi.spyOn(axios, "get").mockImplementation((url) =>
        Promise.resolve({ data: url.includes("shipping-costs") ? [] : { success: false } }),
    );
});

afterEach(() => {
    wrapper?.unmount();
    vi.restoreAllMocks();
});

it("starts on the default and selects another address from the complete picker", async () => {
    const dialog = render();
    expect(summary()).toContain("Featured");
    expect(summary()).not.toContain("Alternate");
    expect(dialog.get('[aria-current="true"]').text()).toContain("Featured");
    expect(dialog.findAll("li")).toHaveLength(2);
    expect(dialog.findAll("li button-stub")).toHaveLength(1);

    await wrapper.get('[aria-haspopup="dialog"]').trigger("click");
    expect(dialog.element.open).toBe(true);
    await dialog.get("li button").trigger("click");
    expect(summary()).toContain("Alternate");
    expect(dialog.element.open).toBe(false);
    expectQuote("alternate");
    await flushPromises();
});

it("falls back to the first address and offers creation when the list is empty", () => {
    render([alternate]);
    expect(summary()).toContain("Alternate");
    wrapper.unmount();

    const dialog = render([]);
    expect(summary()).toContain("No saved addresses yet");
    expect(dialog.text()).toContain("Add Address");
    expect(dialog.findAll("li")).toHaveLength(0);
});

it("keeps the pickup-only notice and hides the address picker trigger", async () => {
    vi.mocked(axios.get).mockImplementation((url) =>
        Promise.resolve({
            data: url.includes("shipping-costs")
                ? [{ warehouse_id: "store", weight: 0, options: [{ courier_code: "PICKUP", name: "Pickup", price: 0 }] }]
                : { success: false },
        }),
    );

    render();
    await flushPromises();
    expect(wrapper.find('[aria-haspopup="dialog"]').exists()).toBe(false);
    expect(summary()).not.toContain("Featured");
    expect(summary()).toContain("A shipping address is not required for this order.");
});

it("selects the newly saved address even if it duplicates an existing address", async () => {
    const dialog = render();
    const created = { ...alternate, id: "new" };
    vi.spyOn(router, "reload").mockImplementation(({ onSuccess }) => {
        void wrapper.setProps({ addresses: [alternate, featured, created] });
        onSuccess({ props: { addresses: [alternate, featured, created] } });
    });

    await dialog.findAll("button-stub").at(-1).trigger("click");
    wrapper.getComponent({ name: "AddressForm" }).vm.$emit("saved", alternate);
    await flushPromises();

    expect(summary()).toContain("Alternate");
    expectQuote("new");
});

it("preserves selection when editing another address and re-quotes an edited active address", async () => {
    const dialog = render([alternate, { ...featured, can_customer_manage: true }]);
    vi.spyOn(router, "reload").mockImplementation(({ onSuccess }) => {
        onSuccess({ props: { addresses: [alternate, featured] } });
    });
    await flushPromises();
    vi.mocked(axios.get).mockClear();

    await dialog.findAll("li button-stub")[0].trigger("click");
    wrapper.getComponent({ name: "AddressForm" }).vm.$emit("saved", alternate);
    await flushPromises();
    expect(summary()).toContain("Featured");
    expect(axios.get).not.toHaveBeenCalled();

    await dialog.findAll("li button-stub")[1].trigger("click");
    wrapper.getComponent({ name: "AddressForm" }).vm.$emit("saved", featured);
    await flushPromises();
    expectQuote("default");
});
