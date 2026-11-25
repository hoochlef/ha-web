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
      # n.vm.network "private_network", ip: "192.168.56.10"
    n.vm.network "private_network", ip: "192.168.122.10"
    n.vm.provider("virtualbox") { |vb| vb.memory = 768 }
  end

  config.vm.define "web1" do |n|
    n.vm.hostname = "web1"
    n.vm.network "private_network", ip: "192.168.122.11"
    # n.vm.network "private_network", ip: "192.168.56.11"
    n.vm.provider("virtualbox") { |vb| vb.memory = 768 }
  end

  config.vm.define "web2" do |n|
    n.vm.hostname = "web2"
      # n.vm.network "private_network", ip: "192.168.56.12"
    n.vm.network "private_network", ip: "192.168.122.12"
    n.vm.provider("virtualbox") { |vb| vb.memory = 768 }
  end

  config.vm.define "data" do |n|
    n.vm.hostname = "data"
      # n.vm.network "private_network", ip: "192.168.56.30"
    n.vm.network "private_network", ip: "192.168.122.30"
    n.vm.provider("virtualbox") { |vb| vb.memory = 512 }
    n.vm.provider "vmware_desktop" do |vmw|
      vmw.vmx["memsize"] = "512"
    end
  end
end
