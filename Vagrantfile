Vagrant.configure("2") do |config|
  # One Debian 12 box published for both VirtualBox and VMware.
  config.vm.box = "bento/debian-12"
  config.vm.box_version = "202510.26.0"

  config.vm.provider "virtualbox" do |vb|
    vb.linked_clone = true
    vb.cpus = 1
  end

  # Start with: vagrant up --provider=vmware_desktop
  config.vm.provider "vmware_desktop" do |vmw|
    vmw.linked_clone = true
    vmw.vmx["numvcpus"] = "1"
    vmw.vmx["memsize"] = "768"
  end

  config.vm.define "baseline" do |n|
    n.vm.hostname = "baseline"
    n.vm.network "private_network", ip: "192.168.122.10"
    n.vm.provider("virtualbox") { |vb| vb.memory = 768 }
  end
end
